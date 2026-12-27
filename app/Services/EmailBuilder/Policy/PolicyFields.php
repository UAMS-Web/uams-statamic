<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Policy;

use Statamic\Events\EntryBlueprintFound;
use Statamic\Fields\Blueprint;
use Statamic\Support\Str;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Tracking;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * Adds the fields the health-privacy rules read to the add-on's blueprints (#2418).
 *
 * The add-on owns the campaign and list blueprints and rewrites the campaign ones, so the
 * site adds its fields to each blueprint as it is found rather than keeping a copy. Saving
 * one of these blueprints in the Control Panel does write a copy, whose fields then no longer
 * follow the policy; the rules still do.
 */
final readonly class PolicyFields
{
    /**
     * The campaign field that says what the campaign is for.
     */
    public const string PURPOSE = 'purpose';

    /**
     * The campaign field that says where a one-off's pasted addresses came from.
     */
    public const string PASTED_PROVENANCE = 'pasted_provenance';

    /**
     * The campaign field that records the authorization basis of a one-off's pasted addresses.
     */
    public const string PASTED_AUTHORIZATION_BASIS = 'pasted_authorization_basis';

    /**
     * The list field that says where the list's addresses came from.
     */
    public const string PROVENANCE = 'provenance';

    /**
     * The list field that records the authorization basis of a patient-derived list.
     */
    public const string AUTHORIZATION_BASIS = 'authorization_basis';

    /**
     * Hold the policy whose values the fields offer.
     *
     * @param  SendingPolicy  $policy  The site's policy.
     */
    public function __construct(private SendingPolicy $policy) {}

    /**
     * Add the fields to a campaign or list blueprint, and leave any other alone.
     *
     * @param  EntryBlueprintFound  $event  The blueprint that was found.
     */
    public function handle(EntryBlueprintFound $event): void
    {
        $blueprint = $event->blueprint;
        if (! $blueprint instanceof Blueprint) {
            return;
        }

        match (Str::after((string) $blueprint->namespace(), 'collections.')) {
            ServiceProvider::campaignCollection() => $this->addToCampaign($blueprint),
            ServiceProvider::listCollection() => $this->addToList($blueprint),
            default => null,
        };
    }

    /**
     * Add the purpose and a one-off's provenance to a campaign, and hold its tracking to the policy.
     *
     * @param  Blueprint  $blueprint  The campaign blueprint, one per template.
     */
    private function addToCampaign(Blueprint $blueprint): void
    {
        $oneOff = ['if' => [CampaignSending::AUDIENCE_FIELD => 'equals '.CampaignSending::TO_ADDRESSES]];

        $blueprint->ensureFieldsInTab([
            self::PURPOSE => [
                'type' => 'select',
                'display' => 'Purpose',
                'instructions' => 'What the campaign is for. It is checked against where the addresses came from. A fundraising campaign uses the Fundraising template.',
                'options' => $this->policy->purposes(),
                'validate' => ['required'],
            ],
            // Required only of a one-off: Statamic checks a hidden field's rules too
            self::PASTED_PROVENANCE => [
                ...$this->provenance('Where the pasted addresses came from.'),
                ...$oneOff,
                'validate' => ['required_if:'.CampaignSending::AUDIENCE_FIELD.','.CampaignSending::TO_ADDRESSES],
            ],
            self::PASTED_AUTHORIZATION_BASIS => [...$this->authorizationBasis(), ...$oneOff],
        ], 'sending');

        // Offer only aggregate tracking on a patient-facing template, and refuse a saved one
        if ($this->policy->isPatientFacing((string) $blueprint->handle())) {
            $blueprint->ensureFieldHasConfig('tracking', [
                'options' => [Tracking::Aggregate->value => 'Aggregate only'],
                'validate' => ['nullable', 'in:'.Tracking::Aggregate->value],
            ]);
        }
    }

    /**
     * Add the provenance and authorization basis to a list.
     *
     * @param  Blueprint  $blueprint  The list blueprint.
     */
    private function addToList(Blueprint $blueprint): void
    {
        $blueprint->ensureFieldsInTab([
            self::PROVENANCE => $this->provenance("Where the list's addresses came from."),
            self::AUTHORIZATION_BASIS => $this->authorizationBasis(),
        ], 'main');
    }

    /**
     * A provenance field.
     *
     * @param  string  $instructions  What the field asks for.
     * @return array<string, mixed>
     */
    private function provenance(string $instructions): array
    {
        return [
            'type' => 'select',
            'display' => 'Provenance',
            'instructions' => $instructions,
            'options' => $this->policy->provenances(),
            'validate' => ['required'],
        ];
    }

    /**
     * An authorization basis field.
     *
     * @return array<string, mixed>
     */
    private function authorizationBasis(): array
    {
        return [
            'type' => 'textarea',
            'display' => 'Authorization basis',
            'instructions' => 'For addresses that came from patient records: the authorization that covers this use. Describe the authorization and where it is kept; name no patient. A campaign to them is blocked without it.',
        ];
    }
}
