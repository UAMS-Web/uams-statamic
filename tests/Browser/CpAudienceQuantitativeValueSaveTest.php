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
function openAudienceQuantitativeValueTerm(string $email, string $password): PendingAwaitablePage
{
    // Not chained: what navigate() returns has one type for PHPStan and another at runtime (see loginToCp())
    $page = loginToCp($email, $password);
    $page->navigate('/cp/taxonomies/audiences/terms/'.AUDIENCE_QUANTITATIVE_VALUE_SLUG.'/default');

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
 * A save that stores nothing fails here with the evidence: each PATCH or POST the page sent
 * after the click, with its status and body, and the error messages the form shows.
 *
 * @param  AwaitableWebpage|Webpage|PendingAwaitablePage|ArrayablePendingAwaitablePage  $page  The page showing the publish form.
 * @param  Closure(LocalizedTerm): bool  $isSaved  Whether the stored term shows the save.
 */
function saveAudienceQuantitativeValueTerm($page, Closure $isSaved): LocalizedTerm
{
    // The Control Panel sends its requests with XMLHttpRequest
    $page->script('(() => { window.__sent = []; const open = XMLHttpRequest.prototype.open;'
        .' XMLHttpRequest.prototype.open = function (method, url, ...rest) {'
        .' if (["PATCH", "POST"].includes(String(method).toUpperCase())) { this.addEventListener("loadend", () => {'
        .' let body = ""; try { body = typeof this.response === "string" ? this.response : JSON.stringify(this.response); } catch (e) { body = String(e); }'
        .' window.__sent.push({ method, url: String(url), status: this.status, body: body.slice(0, 1500) }); }); }'
        .' return open.call(this, method, url, ...rest); }; return true; })()');

    $page->click('Save & Publish');

    for ($waited = 0.0; $waited <= 15.0; $waited += 0.5) {
        $page->wait(0.5);

        $term = audienceQuantitativeValueTerm();
        if ($isSaved($term)) {
            return $term;
        }
    }

    $evidence = $page->script('(() => JSON.stringify({ sent: window.__sent ?? "the page was replaced", path: location.pathname,'
        .' errors: [...document.querySelectorAll("[data-ui-error-message]")].map((e) => e.textContent.trim()) }))()');

    throw new RuntimeException('The term was not saved: '.mustBeString($evidence, 'the save evidence'));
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

// The control for the two cases above: if this one fails too, the fault is in saving a term, not in the fieldtype
it('saves the same term without any quantitative value', function () {
    /** @var string $email */
    $email = $this->cpEmail;
    /** @var string $password */
    $password = $this->cpPassword;

    $term = audienceQuantitativeValueTerm();
    $term->set('measurement_suggested', null);
    $term->set('age_suggested', null);
    $term->save();
    Stache::refresh();

    $page = openAudienceQuantitativeValueTerm($email, $password);
    $page->fill('#field_base_name', 'Starship medical staff');

    $saved = saveAudienceQuantitativeValueTerm($page, fn (LocalizedTerm $term): bool => $term->get('name') === 'Starship medical staff');

    expect($saved->get('measurement_suggested'))->toBeIn([null, []])
        ->and($saved->get('age_suggested'))->toBeIn([null, []]);

    assertNoAppJavaScriptErrors($page);
});
