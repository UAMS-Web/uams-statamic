<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Term;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint as FieldsBlueprint;
use Statamic\Fields\Field;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use Tests\Support\EntriesAndTermsIsolatedTestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\withoutMiddleware;

/**
 * Coverage for UAMS-Web/uams-statamic#2480: an `audiences` term saves with no gender answer.
 *
 * Both gender fields of the `audience` blueprint reuse the person field, whose rule requires an
 * answer unless the person is a separated clinician. An audience has no such field, so without
 * a rule of its own each one was always required.
 *
 * @command  php artisan test --compact tests/Feature/CP/Taxonomies/AudienceTermControlPanelSaveTest.php
 */
uses(EntriesAndTermsIsolatedTestCase::class);

const AUDIENCE_TERM_CP_SAVE_SLUG = 'enterprise-nurses';

/**
 * Resolve the audience under test, or null when there is none.
 */
function audienceTermCpSaveFind(): ?LocalizedTerm
{
    $term = Term::find('audiences::'.AUDIENCE_TERM_CP_SAVE_SLUG);

    return $term instanceof LocalizedTerm ? $term : null;
}

/**
 * The values both the stored term and the Control Panel form hold, apart from gender.
 *
 * @return array<string, mixed> The values, keyed by field handle.
 */
function audienceTermCpSaveValues(): array
{
    return [
        'title' => 'Enterprise nurses',
        'name' => 'Enterprise nurses',
        'schema_type' => [
            'selections' => ['Audience', 'PeopleAudience', 'MedicalAudience'],
            'value' => 'MedicalAudience',
            'chain_complete' => true,
        ],
    ];
}

/**
 * Store a medical audience, then save it through the Control Panel under a new name.
 *
 * @param  array{gender_suggested: string|null, gender_required: string|null}  $gender  The two answers the form sends.
 * @return LocalizedTerm The term as stored after the save.
 */
function audienceTermCpSave(array $gender): LocalizedTerm
{
    $term = mustBe(TaxonomyTerm::class, Term::make(), 'the new term');
    $term->taxonomy('audiences');
    $term->slug(AUDIENCE_TERM_CP_SAVE_SLUG);
    $term->blueprint('audience');
    $term->dataForLocale('default', [...audienceTermCpSaveValues(), ...array_filter($gender)]);
    $term->save();

    // The user is never saved, so nothing is written to the `users/` submodule
    /** @var Statamic\Auth\User $user */
    $user = User::make();
    $user->email('chapel@example.com');
    $user->makeSuper();

    withoutMiddleware(PreventRequestForgery::class);
    actingAs($user);

    patchJson(route('statamic.cp.taxonomies.terms.update', ['audiences', AUDIENCE_TERM_CP_SAVE_SLUG, 'default']), [
        ...audienceTermCpSaveValues(),
        ...$gender,
        'name' => 'Nurses of the Enterprise',
        'slug' => AUDIENCE_TERM_CP_SAVE_SLUG,
        'published' => true,
        '_localized' => [],
    ])->assertOk();

    return mustBe(LocalizedTerm::class, audienceTermCpSaveFind(), 'the saved term');
}

afterEach(function (): void {
    $term = audienceTermCpSaveFind()?->term();

    if ($term instanceof TaxonomyTerm) {
        $term->delete();
    }
});

it('saves a medical audience with no gender answer', function (): void {
    $saved = audienceTermCpSave(['gender_suggested' => null, 'gender_required' => null]);

    expect($saved->get('name'))->toBe('Nurses of the Enterprise')
        ->and($saved->get('gender_suggested'))->toBeNull()
        ->and($saved->get('gender_required'))->toBeNull();
})->coversNothing();

it('keeps a gender an editor has chosen for an audience', function (): void {
    $saved = audienceTermCpSave(['gender_suggested' => 'Female', 'gender_required' => 'Other']);

    expect($saved->get('name'))->toBe('Nurses of the Enterprise')
        ->and($saved->get('gender_suggested'))->toBe('Female')
        ->and($saved->get('gender_required'))->toBe('Other');
})->coversNothing();

it('still asks for a gender on a person', function (): void {
    $blueprint = mustBe(FieldsBlueprint::class, Blueprint::find('collections.people::person'), 'the person blueprint');
    $gender = mustBe(Field::class, $blueprint->field('gender'), 'the gender field of a person');

    expect(data_get($gender->rules(), 'gender'))->toContain('required_unless:clinical_separated_query,true');
})->coversNothing();
