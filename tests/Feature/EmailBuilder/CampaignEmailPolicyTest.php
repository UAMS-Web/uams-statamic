<?php

declare(strict_types=1);

use App\Providers\CampaignEmailPolicyServiceProvider;
use App\Services\EmailBuilder\Policy\Audience;
use App\Services\EmailBuilder\Policy\HealthPrivacyRules;
use App\Services\EmailBuilder\Policy\PolicyFields;
use App\Services\EmailBuilder\Policy\Rules\AuthorizationBasis;
use App\Services\EmailBuilder\Policy\Rules\FundraisingOptOut;
use App\Services\EmailBuilder\Policy\Rules\PurposeAndProvenance;
use App\Services\EmailBuilder\Policy\Rules\RecipientTracking;
use App\Services\EmailBuilder\Policy\SendingPolicy;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Psr\Log\NullLogger;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver;
use UAMSWeb\Aether\EmailBuilder\EmailSets;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\Sending\ApprovalStatus;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendRefused;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;
use UAMSWeb\Aether\MultisiteIdentities\Support\IdentityGlobalSet;

/**
 * The site's health-privacy rules for campaign email (#2418): each blocker fires and clears on
 * a real campaign, a blocked campaign cannot be approved, and a permitted one is dispatched.
 *
 * The policy values here are the test's own, not the site's.
 *
 * @command php artisan test --compact tests/Feature/EmailBuilder/CampaignEmailPolicyTest.php
 */
uses(StacheIsolatedTestCase::class);
covers(
    Audience::class,
    AuthorizationBasis::class,
    CampaignEmailPolicyServiceProvider::class,
    FundraisingOptOut::class,
    HealthPrivacyRules::class,
    PolicyFields::class,
    PurposeAndProvenance::class,
    RecipientTracking::class,
    SendingPolicy::class,
);

const CAMPAIGN_POLICY_OPT_OUT = 'To stop receiving Starfleet fundraising messages, write to the bridge.';

/**
 * Save an entry of a shipped collection.
 *
 * @param  array<string, mixed>  $data
 */
function campaignPolicyEntry(string $collection, string $blueprint, string $id, array $data): ConcreteEntry
{
    $entry = Entry::make();
    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id($id);
    $entry->collection($collection);
    $entry->blueprint($blueprint);
    $entry->locale('kirk');
    $entry->slug($id);
    $entry->data($data);
    $entry->save();

    return $entry;
}

/**
 * Save a list of the registry.
 *
 * @param  array<string, mixed>  $data
 */
function campaignPolicyList(array $data, string $id = 'crew-list'): void
{
    campaignPolicyEntry('campaign_lists', 'campaign_list', $id, ['title' => 'Crew '.$id, 'sendy_list_id' => 'sendy-'.$id, ...$data]);
}

/**
 * Save a campaign to the crew list.
 *
 * @param  array<string, mixed>  $data
 */
function campaignPolicyCampaign(array $data, string $template = 'newsletter'): ConcreteEntry
{
    return campaignPolicyEntry('campaigns', $template, 'bridge-report', [
        'title' => 'Bridge report',
        'subject' => 'Bridge report',
        'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'All decks report ready.']]]],
        'audience' => 'lists',
        'lists' => ['crew-list'],
        'sender' => 'bridge',
        ...$data,
    ]);
}

/**
 * The site's own blockers on a campaign, as `rule: message`.
 *
 * @return list<string>
 */
function campaignPolicyBlockers(ConcreteEntry $campaign): array
{
    $blockers = array_filter(app(CampaignPreflight::class)->check($campaign)->blockers(), static fn (Finding $finding): bool => str_starts_with($finding->rule, 'uams.'));

    return array_values(array_map(static fn (Finding $finding): string => "{$finding->rule}: {$finding->message}", $blockers));
}

/**
 * The blueprint of an entry, with the fields added as it is found.
 */
function campaignPolicyBlueprint(ConcreteEntry $entry): Blueprint
{
    $blueprint = $entry->blueprint();

    return $blueprint instanceof Blueprint ? $blueprint : throw new RuntimeException('The entry has no blueprint.');
}

/**
 * One setting of a blueprint's field, or null when the blueprint has no such field.
 */
function campaignPolicyFieldConfig(Blueprint $blueprint, string $field, string $key): mixed
{
    $found = $blueprint->field($field);

    return $found instanceof Field ? $found->get($key) : null;
}

/**
 * The handles of the fields that fail validation when these values are saved.
 *
 * @param  array<string, mixed>  $values
 * @return list<string>
 */
function campaignPolicyErrors(Blueprint $blueprint, array $values): array
{
    $errors = [];
    try {
        $fields = $blueprint->fields()->addValues($values);
        $fields instanceof Fields ? $fields->validate() : throw new RuntimeException('The blueprint has no fields.');
    } catch (ValidationException $validationException) {
        $errors = array_keys($validationException->errors());
    }

    return $errors;
}

beforeEach(function (): void {
    Storage::fake('local');

    // One site, with the shipped collections made for it
    Site::setSites(['kirk' => ['name' => 'Kirk Health', 'url' => 'http://localhost/', 'locale' => 'en_US']]);
    app()->forgetInstance(CollectionRepository::class);
    Collection::clearResolvedInstance(CollectionRepository::class);

    // Its postal address, which the add-on's own rules need
    $set = GlobalSet::make(IdentityGlobalSet::handle());
    if (! $set instanceof ConcreteGlobalSet) {
        throw new RuntimeException('GlobalSet::make() did not return a global set.');
    }

    $set->title('UAMS Multisite Settings');
    $set->sites(['kirk' => null]);
    $set->save();
    $variables = $set->makeLocalization('kirk');
    if (! $variables instanceof Variables) {
        throw new RuntimeException('makeLocalization() did not return variables.');
    }

    $variables->data(['subject' => 'non_entity', 'mailing_address' => ['street_address' => '1 Starfleet Way', 'city' => 'Little Rock', 'state_province_region_american' => 'AR', 'postal_code' => '72205', 'country' => 'US', 'preset' => 'american']]);
    $variables->save();

    // A policy of the test's own, an approved sender whose domain passes, and a log for a service
    config([
        'campaign-email-policy.permitted' => ['public_information' => ['self_signup', 'patient_derived', 'business_associate'], 'fundraising' => ['self_signup']],
        'campaign-email-policy.fundraising_notices' => [CAMPAIGN_POLICY_OPT_OUT],
        'campaign-email-policy.not_patient_facing_templates' => [],
        'aether-email-builder.sending.senders' => ['bridge' => ['name' => 'The bridge', 'email' => 'bridge@example.test', 'reply_to' => 'bridge@example.test']],
        'aether-email-builder.sending.dkim_selectors' => ['example.test' => ['s1']],
    ]);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function txt(string $host): array
        {
            return match ($host) {
                'example.test' => ['v=spf1 -all'],
                '_dmarc.example.test' => ['v=DMARC1; p=reject'],
                's1._domainkey.example.test' => ['v=DKIM1; p=abc'],
                default => [],
            };
        }
    });
    app()->forgetInstance(Senders::class);
    app()->forgetInstance(SendStore::class);
    app()->forgetInstance(PreflightRules::class);
    app()->instance(CampaignDispatcher::class, new LogDispatcher(new NullLogger));
});

afterEach(function (): void {
    $set = GlobalSet::findByHandle(IdentityGlobalSet::handle());
    if ($set instanceof ConcreteGlobalSet) {
        $set->delete();
    }
});

it('approves and dispatches a campaign whose purpose its list permits', function (): void {
    $log = new LogDispatcher(new NullLogger);
    app()->instance(CampaignDispatcher::class, $log);
    campaignPolicyList(['provenance' => 'self_signup']);
    $campaign = campaignPolicyCampaign(['purpose' => 'public_information']);
    $sending = app(CampaignSending::class);

    $sending->approve($campaign, 'spock');
    $sending->send($campaign, 'uhura');

    expect(array_map(static fn (SendRecord $record): array => $record->listIds, $log->dispatched()))->toBe([['sendy-crew-list']]);
});

it('refuses to approve or send a blocked campaign, and shows the rule and its authority', function (): void {
    campaignPolicyList(['provenance' => 'patient_derived']);
    $campaign = campaignPolicyCampaign(['purpose' => 'public_information']);
    $sending = app(CampaignSending::class);

    expect($sending->blockers($campaign))->toBe(["No authorization basis is recorded for the list 'Crew crew-list', which may come from patient records. Record it beside the provenance. (uams.authorization_basis; ".AuthorizationBasis::AUTHORITY.')'])
        ->and(fn () => $sending->approve($campaign, 'spock'))->toThrow(SendRefused::class)
        ->and(fn () => $sending->send($campaign, 'uhura'))->toThrow(SendRefused::class);
});

it('blocks a patient-derived list until its authorization basis is recorded', function (string $provenance, ?string $basis, bool $blocked): void {
    campaignPolicyList(['provenance' => $provenance, 'authorization_basis' => $basis]);

    expect(campaignPolicyBlockers(campaignPolicyCampaign(['purpose' => 'public_information'])))->toBe($blocked
        ? ["uams.authorization_basis: No authorization basis is recorded for the list 'Crew crew-list', which may come from patient records. Record it beside the provenance."]
        : []);
})->with([
    'none recorded' => ['patient_derived', null, true],
    'only spaces' => ['patient_derived', '   ', true],
    'recorded' => ['patient_derived', 'Signed authorization form 47', false],
    'not classified, none recorded' => ['business_associate', null, true],
    'not patient-derived' => ['self_signup', null, false],
]);

it('blocks a purpose the policy does not permit for the provenance', function (?string $purpose, ?string $provenance, ?string $blocker): void {
    campaignPolicyList(['provenance' => $provenance]);

    expect(campaignPolicyBlockers(campaignPolicyCampaign(['purpose' => $purpose])))->toBe($blocker === null ? [] : ['uams.purpose_and_provenance: '.$blocker]);
})->with([
    'permitted' => ['public_information', 'self_signup', null],
    'not permitted for the provenance' => ['public_information', 'public_press', "UAMS policy does not permit the purpose 'Public information' for the list 'Crew crew-list', whose provenance is 'Public or press'."],
    'purpose with nothing permitted' => ['marketing', 'self_signup', "UAMS policy does not permit the purpose 'Marketing' for the list 'Crew crew-list', whose provenance is 'Self-signup'."],
    'no purpose' => [null, 'self_signup', 'The campaign has no purpose the policy lists. Pick one on the Sending tab.'],
    'unknown purpose' => ['shore_leave', 'self_signup', 'The campaign has no purpose the policy lists. Pick one on the Sending tab.'],
    'no provenance' => ['public_information', null, "No provenance the policy lists is recorded for the list 'Crew crew-list'. Record where the addresses came from."],
    'unknown provenance' => ['public_information', 'unlisted_source', "No provenance the policy lists is recorded for the list 'Crew crew-list'. Record where the addresses came from."],
]);

it('checks every list a campaign goes to', function (): void {
    campaignPolicyList(['provenance' => 'patient_derived']);
    campaignPolicyList(['provenance' => 'public_press'], 'press-list');
    campaignPolicyList(['provenance' => 'patient_derived'], 'sickbay-list');

    expect(campaignPolicyBlockers(campaignPolicyCampaign(['purpose' => 'public_information', 'lists' => ['crew-list', 'press-list', 'sickbay-list']])))->toBe([
        "uams.authorization_basis: No authorization basis is recorded for the list 'Crew crew-list', which may come from patient records. Record it beside the provenance.",
        "uams.authorization_basis: No authorization basis is recorded for the list 'Crew sickbay-list', which may come from patient records. Record it beside the provenance.",
        "uams.purpose_and_provenance: UAMS policy does not permit the purpose 'Public information' for the list 'Crew press-list', whose provenance is 'Public or press'.",
    ]);
});

it('blocks every send under the policy the site ships until its values are set', function (): void {
    config(['campaign-email-policy' => require config_path('campaign-email-policy.php')]);
    campaignPolicyList(['provenance' => 'self_signup']);

    expect(campaignPolicyBlockers(campaignPolicyCampaign(['purpose' => 'public_information'])))->toHaveCount(1)
        ->and(campaignPolicyBlockers(campaignPolicyCampaign(['purpose' => 'fundraising'], 'fundraising')))
        ->toContain('uams.fundraising_opt_out: The site has no fundraising opt-out language set, so no fundraising campaign can be sent.');
});

it('holds the pasted addresses of a one-off to the same rules, from its own fields', function (?string $provenance, ?string $basis, array $blockers): void {
    // The list would pass, so only the campaign's own fields can block or clear it
    campaignPolicyList(['provenance' => 'self_signup']);

    expect(campaignPolicyBlockers(campaignPolicyCampaign(['purpose' => 'public_information', 'audience' => 'addresses', 'pasted_provenance' => $provenance, 'pasted_authorization_basis' => $basis])))->toBe($blockers);
})->with([
    'no provenance' => [null, null, ['uams.purpose_and_provenance: No provenance the policy lists is recorded for the pasted addresses. Record where the addresses came from.']],
    'patient-derived, no basis' => ['patient_derived', null, ['uams.authorization_basis: No authorization basis is recorded for the pasted addresses, which may come from patient records. Record it beside the provenance.']],
    'patient-derived, with a basis' => ['patient_derived', 'Signed form', []],
    'permitted' => ['self_signup', null, []],
]);

it('reads the unsaved values of an editor in live preview', function (): void {
    campaignPolicyList(['provenance' => 'self_signup']);
    $campaign = campaignPolicyCampaign(['purpose' => 'public_information']);
    $campaign->setSupplement('purpose', 'marketing');

    expect(campaignPolicyBlockers($campaign))->toHaveCount(1);
});

it('reads a field as empty when the check has no campaign entry', function (): void {
    expect(Audience::field(null, PolicyFields::PURPOSE))->toBe('');
});

it('offers the fundraising template with the newsletter sets that are on, and not at all when none is', function (array $disabled, ?array $expected): void {
    // Register again over an email set list with these turned off
    $sets = new EmailSets;
    $sets->register($disabled);
    app()->instance(EmailTemplateRegistry::class, new EmailTemplateRegistry($sets));
    new CampaignEmailPolicyServiceProvider(app())->boot();

    $offered = app(EmailTemplateRegistry::class)->find('fundraising')?->sets;
    expect($offered)->toBe($expected);
})->with([
    'two off' => [['email_news', 'email_events'], ['email_heading', 'email_text', 'email_button', 'email_image', 'email_divider', 'email_spacer', 'email_people']],
    'all off' => [array_keys(EmailSets::SETS), null],
]);

it('puts the opt-out language in both parts of a fundraising campaign, whatever its content says', function (): void {
    campaignPolicyList(['provenance' => 'self_signup']);
    $campaign = campaignPolicyCampaign(['purpose' => 'fundraising', 'notices' => [], 'fundraising_notices' => []], 'fundraising');
    $compiled = app(CampaignCompiler::class)->compile($campaign);

    expect($compiled->html->html)->toContain(CAMPAIGN_POLICY_OPT_OUT)
        ->and($compiled->text)->toContain(CAMPAIGN_POLICY_OPT_OUT)
        ->and(campaignPolicyBlockers($campaign))->toBe([]);
});

it('blocks a fundraising campaign on a template whose footer has no opt-out language', function (): void {
    campaignPolicyList(['provenance' => 'self_signup']);
    $campaign = campaignPolicyCampaign(['purpose' => 'fundraising']);

    expect(app(CampaignCompiler::class)->compile($campaign)->html->html)->not->toContain(CAMPAIGN_POLICY_OPT_OUT)
        ->and(campaignPolicyBlockers($campaign))->toBe(['uams.fundraising_opt_out: A fundraising campaign must be written on the Fundraising template, whose footer carries the opt-out language.']);
});

it('blocks per-recipient tracking on every template not named as not patient-facing', function (string $tracking, array $excused, bool $blocked): void {
    config(['campaign-email-policy.not_patient_facing_templates' => $excused]);
    campaignPolicyList(['provenance' => 'self_signup']);
    $campaign = campaignPolicyCampaign(['purpose' => 'public_information', 'tracking' => $tracking, 'tracking_justification' => 'Captain asked.']);

    expect(campaignPolicyBlockers($campaign))->toBe($blocked
        ? ["uams.recipient_tracking: Per-recipient tracking cannot be used on the 'Newsletter' template, which is treated as patient-facing. Choose aggregate-only tracking."]
        : []);
})->with([
    'per recipient' => ['per_recipient', [], true],
    'per recipient, another template excused' => ['per_recipient', ['fundraising'], true],
    'per recipient, excused' => ['per_recipient', ['newsletter'], false],
    'aggregate' => ['aggregate', [], false],
]);

it('takes a campaign for a one-off only where the add-on does', function (): void {
    // The add-on sends this one to its lists, so the pasted fields must not stand in for them
    campaignPolicyList(['provenance' => 'patient_derived']);
    $campaign = campaignPolicyCampaign(['purpose' => 'public_information', 'audience' => 'addresses ', 'pasted_provenance' => 'self_signup']);

    expect(CampaignSending::isOneOff($campaign))->toBeFalse()
        ->and(campaignPolicyBlockers($campaign))->toHaveCount(1);
});

it('checks an approved campaign again when it is sent', function (): void {
    campaignPolicyList(['provenance' => 'self_signup']);
    $campaign = campaignPolicyCampaign(['purpose' => 'public_information']);
    $sending = app(CampaignSending::class);
    $sending->approve($campaign, 'spock');

    campaignPolicyList(['provenance' => 'public_press']);

    expect(fn () => $sending->send($campaign, 'uhura'))->toThrow(SendRefused::class, 'uams.purpose_and_provenance');
});

it('voids an approval when a field the policy reads changes to another value the rules allow', function (string $audience, array $campaignChange, array $listChange): void {
    config(['campaign-email-policy.permitted' => ['public_information' => ['patient_derived', 'business_associate'], 'treatment' => ['patient_derived']]]);
    $list = ['provenance' => 'patient_derived', 'authorization_basis' => 'Signed form 47'];
    $fields = ['purpose' => 'public_information', 'audience' => $audience, 'lists' => $audience === 'lists' ? ['crew-list'] : [], 'pasted_provenance' => 'patient_derived', 'pasted_authorization_basis' => 'Signed form 47'];
    campaignPolicyList($list);
    $campaign = campaignPolicyCampaign($fields);
    $sending = app(CampaignSending::class);
    if ($audience === 'addresses') {
        $sending->setRecipients($campaign, 'sulu@example.test', 'chekov');
    }

    $sending->approve($campaign, 'spock');

    // Saving the same values again leaves the approval standing, so only the change can void it
    campaignPolicyList($list);
    $same = campaignPolicyCampaign($fields);
    expect($sending->status($same))->toBe(ApprovalStatus::Approved);

    /** @var array<string, string> $listChange */
    campaignPolicyList([...$list, ...$listChange]);
    /** @var array<string, string> $campaignChange */
    $changed = campaignPolicyCampaign([...$fields, ...$campaignChange]);

    expect(campaignPolicyBlockers($changed))->toBe([])
        ->and($sending->status($changed))->toBe(ApprovalStatus::Pending)
        ->and(fn () => $sending->send($changed, 'uhura'))->toThrow(SendRefused::class);
})->with([
    'the purpose' => ['lists', ['purpose' => 'treatment'], []],
    'the provenance of pasted addresses' => ['addresses', ['pasted_provenance' => 'business_associate'], []],
    'the authorization basis of pasted addresses' => ['addresses', ['pasted_authorization_basis' => 'Signed form 48'], []],
    'the provenance of a list' => ['lists', [], ['provenance' => 'business_associate']],
    'the authorization basis of a list' => ['lists', [], ['authorization_basis' => 'Signed form 48']],
]);

it('requires a provenance of pasted addresses, and never of a campaign to lists', function (string $audience, bool $required): void {
    // The Control Panel leaves out a hidden field, so neither campaign has the pasted one
    $errors = campaignPolicyErrors(campaignPolicyBlueprint(campaignPolicyCampaign([])), ['title' => 'Bridge report', 'purpose' => 'public_information', 'audience' => $audience]);

    expect(in_array('pasted_provenance', $errors, true))->toBe($required);
})->with([
    'lists' => ['lists', false],
    'addresses' => ['addresses', true],
]);

it('refuses to save per-recipient tracking on a patient-facing template', function (): void {
    $blueprint = campaignPolicyBlueprint(campaignPolicyCampaign([]));
    $values = ['title' => 'Bridge report', 'subject' => 'Bridge report', 'purpose' => 'public_information', 'tracking' => 'per_recipient', 'tracking_justification' => 'Captain asked.'];
    $errors = campaignPolicyErrors($blueprint, $values);

    expect($errors)->toContain('tracking')
        ->and(campaignPolicyFieldConfig($blueprint, 'tracking', 'options'))->toBe(['aggregate' => 'Aggregate only']);
});

it('offers per-recipient tracking on a template that is not patient-facing', function (): void {
    config(['campaign-email-policy.not_patient_facing_templates' => ['newsletter']]);

    expect(campaignPolicyFieldConfig(campaignPolicyBlueprint(campaignPolicyCampaign([])), 'tracking', 'options'))->toHaveKey('per_recipient');
});

it('offers each policy field with the type, label and hint an editor reads', function (): void {
    campaignPolicyList([]);
    $list = Entry::find('crew-list');
    $campaign = campaignPolicyBlueprint(campaignPolicyCampaign([]));
    $listBlueprint = campaignPolicyBlueprint($list instanceof ConcreteEntry ? $list : throw new RuntimeException('No list.'));
    $shown = static fn (Blueprint $blueprint, string $field): array => array_map(
        static fn (string $key): mixed => campaignPolicyFieldConfig($blueprint, $field, $key),
        ['type', 'display', 'instructions'],
    );
    $basis = 'For addresses that came from patient records: the authorization that covers this use. Describe the authorization and where it is kept; name no patient. A campaign to them is blocked without it.';

    expect($shown($campaign, 'purpose'))->toBe(['select', 'Purpose', 'What the campaign is for. It is checked against where the addresses came from. A fundraising campaign uses the Fundraising template.'])
        ->and($shown($campaign, 'pasted_provenance'))->toBe(['select', 'Provenance', 'Where the pasted addresses came from.'])
        ->and($shown($campaign, 'pasted_authorization_basis'))->toBe(['textarea', 'Authorization basis', $basis])
        ->and($shown($listBlueprint, 'provenance'))->toBe(['select', 'Provenance', "Where the list's addresses came from."])
        ->and($shown($listBlueprint, 'authorization_basis'))->toBe(['textarea', 'Authorization basis', $basis]);
});

it('accepts aggregate tracking, or none chosen, on a patient-facing template', function (?string $tracking): void {
    $errors = campaignPolicyErrors(campaignPolicyBlueprint(campaignPolicyCampaign([])), [
        'title' => 'Bridge report',
        'subject' => 'Bridge report',
        'purpose' => 'public_information',
        'tracking' => $tracking,
    ]);

    expect($errors)->not->toContain('tracking');
})->with([
    'aggregate' => ['aggregate'],
    'none' => [null],
]);

it('treats a campaign blueprint with no handle as patient-facing', function (): void {
    $blueprint = BlueprintFacade::makeFromFields(['tracking' => ['type' => 'select', 'options' => ['aggregate' => 'Aggregate', 'per_recipient' => 'Per recipient']]]);
    $blueprint->setNamespace('collections.campaigns');
    app(PolicyFields::class)->handle(new EntryBlueprintFound($blueprint));

    expect(campaignPolicyFieldConfig($blueprint, 'tracking', 'options'))->toBe(['aggregate' => 'Aggregate only']);
});

it('adds the policy fields to the campaign and list blueprints and to no other', function (): void {
    campaignPolicyList([]);
    $list = Entry::find('crew-list');
    $campaign = campaignPolicyBlueprint(campaignPolicyCampaign([]));
    $listBlueprint = campaignPolicyBlueprint($list instanceof ConcreteEntry ? $list : throw new RuntimeException('No list.'));

    expect(campaignPolicyFieldConfig($campaign, 'purpose', 'validate'))->toBe(['required'])
        ->and(campaignPolicyFieldConfig($campaign, 'purpose', 'options'))->toHaveKeys(['treatment', 'health_care_operations', 'marketing', 'fundraising', 'public_information'])
        ->and(campaignPolicyFieldConfig($campaign, 'pasted_provenance', 'if'))->toBe(['audience' => 'equals addresses'])
        ->and(campaignPolicyFieldConfig($campaign, 'pasted_authorization_basis', 'if'))->toBe(['audience' => 'equals addresses'])
        ->and(campaignPolicyFieldConfig($campaign, 'provenance', 'type'))->toBeNull()
        ->and(campaignPolicyFieldConfig($listBlueprint, 'provenance', 'validate'))->toBe(['required'])
        ->and(campaignPolicyFieldConfig($listBlueprint, 'provenance', 'options'))->toHaveKeys(['self_signup', 'patient_derived'])
        ->and(campaignPolicyFieldConfig($listBlueprint, 'authorization_basis', 'type'))->toBe('textarea')
        ->and(campaignPolicyFieldConfig($listBlueprint, 'purpose', 'type'))->toBeNull();

    // A blueprint of another collection, and an event with none, are left alone
    $other = BlueprintFacade::makeFromFields(['title' => ['type' => 'text']]);
    $other->setNamespace('collections.posts');
    $other->setHandle('post');
    app(PolicyFields::class)->handle(new EntryBlueprintFound($other));
    app(PolicyFields::class)->handle(new EntryBlueprintFound(null));
    expect(array_filter(['purpose', 'provenance', 'authorization_basis'], static fn (string $field): bool => campaignPolicyFieldConfig($other, $field, 'type') !== null))->toBe([]);
});
