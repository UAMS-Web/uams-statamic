<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Assert;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Term;
use Statamic\Fields\Blueprint as BlueprintContract;
use Statamic\Fields\Field;
use Statamic\Taxonomies\LocalizedTerm;
use Tests\Support\ContentSubmodule;
use Tests\Support\TermSaveValidation;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Locks the UAMS-Web/uams-statamic#2288 CIP code fields on the six specialty term
 * blueprints: a required yes/no question, and a code field shown only on a yes,
 * required when shown and written as a six-digit CIP code (`##.####`). The pair
 * matches the one UAMS-Web/uams-statamic#2287 added to the `fields_of_study` term,
 * and the code field is asserted identical to that one so the seven copies cannot
 * drift apart.
 *
 * @command  php artisan test --compact tests/Feature/Blueprints/SpecialtyCipCodeBlueprintTest.php
 */

/**
 * The six specialty term blueprints, by taxonomy handle, with the noun each question uses.
 *
 * @return array<string, array{string, string}>
 */
function specialtyCipCodeBlueprints(): array
{
    return [
        'specialties_acgme' => ['taxonomies.specialties_acgme.specialty_acgme', 'specialty or subspecialty'],
        'specialties_aoa' => ['taxonomies.specialties_aoa.specialty_aoa', 'specialty or subspecialty'],
        'specialties_non_accredited' => ['taxonomies.specialties_non_accredited.specialty_non_accredited', 'specialty or subspecialty'],
        'other_specialties' => ['taxonomies.other_specialties.other_specialty', 'specialty or subspecialty'],
        'research_specialties_acgme' => ['taxonomies.research_specialties_acgme.research_specialty_acgme', 'research specialty or subspecialty'],
        'research_specialties_non_accredited' => ['taxonomies.research_specialties_non_accredited.research_specialty_non_accredited', 'research specialty or subspecialty'],
    ];
}

/**
 * Resolve a term blueprint by its namespaced handle.
 */
function specialtyCipCodeBlueprint(string $handle): BlueprintContract
{
    return mustBe(BlueprintContract::class, Blueprint::find($handle), "the {$handle} blueprint");
}

/**
 * Resolve a field on a term blueprint by handle.
 */
function specialtyCipCodeField(string $blueprint, string $handle): Field
{
    return mustBe(Field::class, specialtyCipCodeBlueprint($blueprint)->field($handle), "the {$handle} field on {$blueprint}");
}

/**
 * Every committed term of a taxonomy, resolved by id as the Control Panel editor loads it.
 *
 * The listing carries one row per site, so each term is kept once.
 *
 * @return array<string, LocalizedTerm> Keyed by term id
 */
function specialtyCipCodeTerms(string $taxonomy): array
{
    $terms = [];

    foreach (Term::whereTaxonomy($taxonomy) as $listed) {
        $id = data_get($listed, 'id');
        Assert::assertIsString($id, "A listed {$taxonomy} term has no string id.");
        $terms[$id] ??= mustBe(LocalizedTerm::class, Term::find($id), "the {$taxonomy} term {$id}");
    }

    return $terms;
}

it('asks a required yes or no question about the CIP code', function (string $blueprint, string $noun): void {
    $field = specialtyCipCodeField($blueprint, 'cip_code_query');

    expect($field->type())->toBe('true_false')
        ->and($field->display())->toBe("Does this {$noun} have a U.S. Department of Education Classification of Instructional Programs (CIP) code?")
        ->and($field->get('validate'))->toBe(['required']);
})->with(specialtyCipCodeBlueprints())->coversNothing();

it('shows the CIP code only on a yes, and requires it when shown', function (string $blueprint): void {
    $field = specialtyCipCodeField($blueprint, 'cip_code');

    expect($field->type())->toBe('text')
        ->and($field->display())->toBe('CIP Code')
        ->and($field->get('if'))->toBe(['cip_code_query' => 'equals true'])
        ->and($field->get('validate'))->toBe(['required', 'sometimes', 'regex:/^\d{2}\.\d{4}$/D']);
})->with(specialtyCipCodeBlueprints())->coversNothing();

it('defines the CIP code field exactly as the fields of study term does', function (string $blueprint): void {
    $reference = specialtyCipCodeField('taxonomies.fields_of_study.field_of_study', 'cip_code');

    expect(specialtyCipCodeField($blueprint, 'cip_code')->config())->toBe($reference->config());
})->with(specialtyCipCodeBlueprints())->coversNothing();

it('places the two fields directly after the subject matter, question first', function (string $blueprint): void {
    $handles = specialtyCipCodeBlueprint($blueprint)->fields()->all()->keys()->all();

    expect(array_slice($handles, (int) array_search('subject_matter', $handles, true), 3))
        ->toBe(['subject_matter', 'cip_code_query', 'cip_code']);
})->with(specialtyCipCodeBlueprints())->coversNothing();

it('accepts only a six-digit CIP code', function (string $blueprint): void {
    $rules = mustBeArray(specialtyCipCodeField($blueprint, 'cip_code')->rules(), 'the cip_code rules');
    $accepts = static fn (string $value): bool => Validator::make(['cip_code' => $value], $rules)->passes();

    expect($accepts('51.1201'))->toBeTrue()
        ->and($accepts('51.12'))->toBeFalse()
        ->and($accepts('511201'))->toBeFalse()
        ->and($accepts('51.12011'))->toBeFalse()
        ->and($accepts("51.1201\n"))->toBeFalse();
})->with(specialtyCipCodeBlueprints())->coversNothing();

it('asks every existing term the unanswered question on save, and adds nothing else', function (string $taxonomy, int $count): void {
    $terms = specialtyCipCodeTerms($taxonomy);

    // Skip without the content submodule, and fail when it is present
    if ($count > 0 && $terms === []) {
        ContentSubmodule::reportMissing("the {$taxonomy} terms");
    }

    $added = [];

    foreach ($terms as $id => $localized) {
        // What this change adds is what answering the question takes away; a field a
        // term already left unanswered before it is rejected either way
        $added[$id] = array_values(array_diff(
            TermSaveValidation::rejectedFields($localized),
            TermSaveValidation::rejectedFields($localized, ['cip_code_query' => false]),
        ));
    }

    expect($added)->toHaveCount($count)
        ->each->toBe(['cip_code_query']);
})->with([
    'specialties_acgme' => ['specialties_acgme', 146],
    'specialties_aoa' => ['specialties_aoa', 78],
    'specialties_non_accredited' => ['specialties_non_accredited', 3],
    'other_specialties' => ['other_specialties', 0],
    'research_specialties_acgme' => ['research_specialties_acgme', 2],
    'research_specialties_non_accredited' => ['research_specialties_non_accredited', 0],
])->coversNothing();

it('saves an existing term once the question is answered, and rejects a yes without a valid code', function (): void {
    $term = Term::find('specialties_acgme::allergy-and-immunology');

    // Skip without the content submodule, and fail when it is present
    if (! $term instanceof LocalizedTerm) {
        ContentSubmodule::reportMissing('the specialties_acgme::allergy-and-immunology term');
    }

    $term = mustBe(LocalizedTerm::class, $term, 'the allergy and immunology term');

    expect(TermSaveValidation::rejectedFields($term, ['cip_code_query' => false, 'cip_code' => null]))->toBe([])
        ->and(TermSaveValidation::rejectedFields($term, ['cip_code_query' => true, 'cip_code' => '51.1201']))->toBe([])
        ->and(TermSaveValidation::rejectedFields($term, ['cip_code_query' => true, 'cip_code' => null]))->toBe(['cip_code'])
        ->and(TermSaveValidation::rejectedFields($term, ['cip_code_query' => true, 'cip_code' => '51.12']))->toBe(['cip_code']);
})->coversNothing();
