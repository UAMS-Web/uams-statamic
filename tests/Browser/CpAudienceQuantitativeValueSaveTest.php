<?php

declare(strict_types=1);

use Pest\Browser\Api\ArrayablePendingAwaitablePage;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Api\Webpage;
use Statamic\Auth\User;
use Statamic\Facades\Stache;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;

/*
 | Does an `audiences` term keep its `quantitative_value` fields through the
 | Control Panel, now that `uams-web/aether-fieldtypes` provides the fieldtype
 | and the site has no copy of its own (#2475)?
 |
 | The `audience` blueprint is the site's own use of the fieldtype, in both of
 | its modes: `measurement_suggested` holds numbers with a unit code and text,
 | and `age_suggested` holds durations. The fields show only for a schema type
 | such as `MedicalAudience`, so the term stores that type.
 |
 | @command vendor/bin/pest tests/Browser/CpAudienceQuantitativeValueSaveTest.php
 */

const AUDIENCE_QUANTITATIVE_VALUE_SLUG = 'enterprise-medical-staff';

/** The number-mode value the term stores, in the order the fieldtype writes its keys. */
const AUDIENCE_STORED_MEASUREMENT = ['min' => 170.5, 'max' => 190.5, 'unit_code' => 'CMT', 'unit_text' => 'cm'];

/** The duration-mode value the term stores, in the order the fieldtype writes its keys. */
const AUDIENCE_STORED_AGE = ['min' => ['years' => 3], 'max' => ['years' => 12, 'months' => 6]];

/**
 * Read the stored audience term.
 *
 * @return LocalizedTerm The term as the Stache holds it now.
 */
function audienceQuantitativeValueTerm(): LocalizedTerm
{
    return mustBe(LocalizedTerm::class, Term::find('audiences::'.AUDIENCE_QUANTITATIVE_VALUE_SLUG), 'the audience term');
}

/**
 * Log in, open the audience term and wait until its quantitative value fields show.
 *
 * @param  string  $email  The seeded user's email.
 * @param  string  $password  The seeded user's password.
 */
function openAudienceQuantitativeValueTerm(string $email, string $password): AwaitableWebpage|PendingAwaitablePage
{
    $page = loginToCp($email, $password)
        ->navigate('/cp/taxonomies/audiences/terms/'.AUDIENCE_QUANTITATIVE_VALUE_SLUG.'/default');

    waitToSee($page, 'Suggested Measurement', 60.0);
    waitToSee($page, 'Suggested Age', 60.0);

    return $page;
}

/**
 * The text in one of the fieldtype's inputs.
 *
 * @param  AwaitableWebpage|Webpage|PendingAwaitablePage|ArrayablePendingAwaitablePage  $page  The page showing the publish form.
 * @param  string  $idSuffix  The end of the input's id: the field handle and the part, such as `age_suggested_min_years`.
 */
function audienceQuantitativeValueInput($page, string $idSuffix): mixed
{
    return $page->script('(() => document.querySelector('.json_encode('input[id$="'.$idSuffix.'"]', JSON_THROW_ON_ERROR).')?.value ?? null)()');
}

/**
 * Save the open term and wait until the stored term meets a condition.
 *
 * A save the form rejects fails here with the messages the form shows.
 *
 * @param  AwaitableWebpage|Webpage|PendingAwaitablePage|ArrayablePendingAwaitablePage  $page  The page showing the publish form.
 * @param  Closure(LocalizedTerm): bool  $isSaved  Whether the stored term shows the save.
 */
function saveAudienceQuantitativeValueTerm($page, Closure $isSaved): LocalizedTerm
{
    $page->click('Save & Publish');

    for ($waited = 0.0; $waited <= 15.0; $waited += 0.5) {
        $page->wait(0.5);

        $term = audienceQuantitativeValueTerm();
        if ($isSaved($term)) {
            return $term;
        }
    }

    $errors = $page->script('(() => JSON.stringify([...document.querySelectorAll("[data-ui-error-message]")].map((e) => e.textContent.trim())))()');

    throw new RuntimeException('The term was not saved. The form shows: '.mustBeString($errors, 'the form errors'));
}

beforeEach(function () {
    $this->cpEmail = 'audience-quantitative-'.uniqid().'@example.test';
    $this->cpPassword = 'audience-quantitative-password-'.uniqid();
    $this->cpUser = seedCpSuperUser($this->cpEmail, $this->cpPassword);

    $term = mustBe(TaxonomyTerm::class, Term::make(), 'the new term');
    $term->taxonomy('audiences');
    $term->slug(AUDIENCE_QUANTITATIVE_VALUE_SLUG);
    $term->blueprint('audience');
    $term->dataForLocale('default', [
        'title' => 'Enterprise medical staff',
        'name' => 'Enterprise medical staff',
        'schema_type' => [
            'selections' => ['Audience', 'PeopleAudience', 'MedicalAudience'],
            'value' => 'MedicalAudience',
            'chain_complete' => true,
        ],
        'measurement_suggested' => AUDIENCE_STORED_MEASUREMENT,
        'age_suggested' => AUDIENCE_STORED_AGE,
        // Both share the person field, whose rule requires an answer while they show
        'gender_suggested' => 'Other',
        'gender_required' => 'Other',
        'updated_at' => 1_000_000_000,
    ]);
    $term->save();

    Stache::refresh();
});

afterEach(function () {
    $term = Term::find('audiences::'.AUDIENCE_QUANTITATIVE_VALUE_SLUG);
    if ($term instanceof LocalizedTerm) {
        $term->delete();
    }

    /** @var User|null $user */
    $user = $this->cpUser;
    $user?->delete();
    Stache::refresh();
});

it('shows the stored numbers and durations and saves them back unchanged', function () {
    /** @var string $email */
    $email = $this->cpEmail;
    /** @var string $password */
    $password = $this->cpPassword;

    $page = openAudienceQuantitativeValueTerm($email, $password);

    expect([
        audienceQuantitativeValueInput($page, 'measurement_suggested_min'),
        audienceQuantitativeValueInput($page, 'measurement_suggested_max'),
        audienceQuantitativeValueInput($page, 'measurement_suggested_unit_code'),
        audienceQuantitativeValueInput($page, 'measurement_suggested_unit_text'),
        audienceQuantitativeValueInput($page, 'age_suggested_min_years'),
        audienceQuantitativeValueInput($page, 'age_suggested_max_years'),
        audienceQuantitativeValueInput($page, 'age_suggested_max_months'),
    ])->toBe(['170.5', '190.5', 'CMT', 'cm', '3', '12', '6']);

    // Save without touching any field. The save shows as a new `updated_at`.
    $saved = saveAudienceQuantitativeValueTerm($page, fn (LocalizedTerm $term): bool => $term->get('updated_at') !== 1_000_000_000);

    expect($saved->get('updated_at'))->not->toBe(1_000_000_000)
        ->and($saved->get('measurement_suggested'))->toBe(AUDIENCE_STORED_MEASUREMENT)
        ->and($saved->get('age_suggested'))->toBe(AUDIENCE_STORED_AGE);

    assertNoAppJavaScriptErrors($page);
});

it('stores a number typed into the field and leaves the other values alone', function () {
    /** @var string $email */
    $email = $this->cpEmail;
    /** @var string $password */
    $password = $this->cpPassword;

    $page = openAudienceQuantitativeValueTerm($email, $password);
    $page->fill('input[id$="measurement_suggested_max"]', '195.5');

    $expected = [...AUDIENCE_STORED_MEASUREMENT, 'max' => 195.5];
    $saved = saveAudienceQuantitativeValueTerm($page, fn (LocalizedTerm $term): bool => $term->get('measurement_suggested') === $expected);

    expect($saved->get('measurement_suggested'))->toBe($expected)
        ->and($saved->get('age_suggested'))->toBe(AUDIENCE_STORED_AGE);

    assertNoAppJavaScriptErrors($page);
});
