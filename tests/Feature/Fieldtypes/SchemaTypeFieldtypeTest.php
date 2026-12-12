<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use PHPUnit\Framework\Assert;
use Statamic\Fields\Field;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Fieldtypes\SchemaType;

uses(TestCase::class);

/**
 * Unit tests for SchemaType fieldtype (chained vs single normalization).
 *
 * Mutation: 100% on UAMSWeb\Aether\Schema\Fieldtypes\SchemaType (321 mutants, --covered-only).
 *
 * @command  php artisan test --compact tests/Feature/Fieldtypes/SchemaTypeFieldtypeTest.php
 */
it('removes excluded types and their descendants from the single-mode picker (#965)', function () {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'single',
        'multiple' => true,
        'starting_types' => ['MedicalOrganization'],
        'excluded_types' => ['Physician', 'VeterinaryCare'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $values = data_get($fieldtype->preload(), 'single_select_values');

    expect($values)->toContain('Hospital', 'MedicalClinic', 'Pharmacy', 'Dentist', 'DiagnosticLab');
    expect($values)->not->toContain('Physician');
    expect($values)->not->toContain('VeterinaryCare');
});

it('normalizes excluded values out of single-mode storage (#965)', function () {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'single',
        'multiple' => true,
        'starting_types' => ['MedicalOrganization'],
        'excluded_types' => ['Physician', 'VeterinaryCare'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    expect($fieldtype->process(['Hospital', 'Physician']))->toBe(['Hospital']);
});

it('removes excluded types from the chained drill-down and truncates a chain through them (#965)', function () {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['MedicalOrganization'],
        'excluded_types' => ['Physician'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    /** @var list<array<string, mixed>> $childOptions */
    $childOptions = data_get($fieldtype->preload(), 'chained_next_options_by_parent.MedicalOrganization', []);
    $childValues = array_column($childOptions, 'value');
    expect($childValues)->toContain('Hospital');
    expect($childValues)->not->toContain('Physician');

    $out = $fieldtype->process(['selections' => ['MedicalOrganization', 'Physician']]);
    expect(data_get($out, 'selections'))->toBe(['MedicalOrganization']);
});

it('removes an excluded enumeration member from the picker (#965)', function () {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'single',
        'multiple' => true,
        'starting_types' => ['MedicalImagingTechnique'],
        'excluded_types' => ['CT'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $values = data_get($fieldtype->preload(), 'single_select_values');
    expect($values)->toContain('MRI');
    expect($values)->not->toContain('CT');
});

it('removes an excluded enumeration member from the chained drill-down (#965)', function () {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['MedicalImagingTechnique'],
        'excluded_types' => ['CT'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    /** @var list<array<string, mixed>> $rowOptions */
    $rowOptions = data_get($fieldtype->preload(), 'chained_next_options_by_parent.MedicalImagingTechnique', []);
    $rowValues = array_column($rowOptions, 'value');
    expect($rowValues)->toContain('MRI');
    expect($rowValues)->not->toContain('CT');
});

/**
 * UAMS-Web/uams-statamic-archive#966 — explicit "None applies" selectable option.
 *
 * The sentinel is recorded in storage (distinct from empty, so it satisfies
 * `required`) and shown in the CP, but omitted from augmented/JSON-LD output.
 *
 * @param  array<string, mixed>  $overrides
 */
function noneField(array $overrides = []): SchemaType
{
    $field = new Field('path', array_merge([
        'type' => 'schema_type',
        'mode' => 'single',
        'multiple' => true,
        'starting_types' => ['Organization'],
        'none_option' => true,
    ], $overrides));
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    return $fieldtype;
}

it('keeps the None sentinel in single-multiple storage when enabled (#966)', function () {
    expect(noneField()->process([SchemaType::NONE_VALUE]))->toBe([SchemaType::NONE_VALUE]);
});

it('rejects the None sentinel from storage when the option is disabled (#966)', function () {
    expect(noneField(['none_option' => false])->process([SchemaType::NONE_VALUE]))->toBe([]);
});

it('collapses to the None sentinel when mixed with real selections in storage (#966)', function () {
    // Server-side backstop: the sentinel always wins so storage never mixes
    // None with real members (the Vue enforces the same exclusivity in the UI).
    expect(noneField()->process(['Airline', SchemaType::NONE_VALUE]))->toBe([SchemaType::NONE_VALUE]);
});

it('keeps the None sentinel in single-scalar storage when enabled (#966)', function () {
    expect(noneField(['multiple' => false])->process(SchemaType::NONE_VALUE))->toBe(SchemaType::NONE_VALUE);
});

it('omits the None sentinel from augmented single-multiple output (#966)', function () {
    expect(noneField()->augment([SchemaType::NONE_VALUE]))->toBe([]);
    expect(noneField()->augment(['Airline']))->toBe(['Airline']);
});

it('omits the None sentinel from augmented single-scalar output (#966)', function () {
    expect(noneField(['multiple' => false])->augment(SchemaType::NONE_VALUE))->toBeNull();
});

it('lets the None sentinel satisfy a required single-multiple field (#966)', function () {
    $rules = noneField(['required' => true])->extraRules();

    expect(Validator::make(['path' => [SchemaType::NONE_VALUE]], $rules)->passes())->toBeTrue();
    expect(Validator::make(['path' => []], $rules)->passes())->toBeFalse();
});

it('rejects the None sentinel under validation when the option is disabled (#966)', function () {
    $rules = noneField(['required' => true, 'none_option' => false])->extraRules();

    expect(Validator::make(['path' => [SchemaType::NONE_VALUE]], $rules)->passes())->toBeFalse();
});

it('exposes the None option in preload meta when enabled (#966)', function () {
    $preload = noneField(['none_option_label' => 'No relevant specialty'])->preload();

    expect(data_get($preload, 'none_option'))->toBeTrue();
    expect(data_get($preload, 'none_option_label'))->toBe('No relevant specialty');
    expect(data_get($preload, 'none_value'))->toBe(SchemaType::NONE_VALUE);
});

it('reports the None option disabled in preload meta when off (#966)', function () {
    expect(data_get(noneField(['none_option' => false])->preload(), 'none_option'))->toBeFalse();
});

it('preserves real selections when augmenting an array that mixes None with real types (#966)', function () {
    // The sentinel is omitted on output; real members survive (storage enforces
    // exclusivity, so this mixed shape only arises from hand-edited YAML).
    expect(noneField()->augment([SchemaType::NONE_VALUE, 'Airline']))->toBe(['Airline']);
    expect(noneField()->augment(['Airline', SchemaType::NONE_VALUE, 'EducationalOrganization']))
        ->toBe(['Airline', 'EducationalOrganization']);
});

it('treats none_option as off in chained mode even if a blueprint sets it (#966)', function () {
    // None applies is single-mode-only; a hand-edited chained blueprint must not
    // leak the sentinel into the chained terminal-value allow-set.
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Organization'],
        'none_option' => true,
        'required' => true,
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    expect(data_get($fieldtype->preload(), 'none_option'))->toBeFalse();

    $rules = $fieldtype->extraRules();
    $passes = Validator::make(
        ['path' => ['selections' => [SchemaType::NONE_VALUE], 'value' => SchemaType::NONE_VALUE]],
        $rules
    )->passes();
    expect($passes)->toBeFalse();
});

it('rejects the None sentinel from single-scalar storage when disabled (#966)', function () {
    expect(noneField(['multiple' => false, 'none_option' => false])->process(SchemaType::NONE_VALUE))
        ->toBeNull();
});

it('lets the None sentinel satisfy a required single-scalar field, and rejects it when disabled (#966)', function () {
    $enabled = noneField(['multiple' => false, 'required' => true])->extraRules();
    expect(Validator::make(['path' => SchemaType::NONE_VALUE], $enabled)->passes())->toBeTrue();

    $disabled = noneField(['multiple' => false, 'none_option' => false, 'required' => true])->extraRules();
    expect(Validator::make(['path' => SchemaType::NONE_VALUE], $disabled)->passes())->toBeFalse();
});

/**
 * UAMS-Web/uams-statamic#943: the fieldtype's own contract, pinned so every mutant of the class is decided by a
 * test or carries a reason.
 *
 * @param  array<array-key, mixed>  $config  Field config, merged over `type: schema_type`
 */
function schemaTypeFieldtype(array $config = []): SchemaType
{
    $fieldtype = new SchemaType;
    $fieldtype->setField(new Field('path', array_merge(['type' => 'schema_type'], $config)));

    return $fieldtype;
}

/**
 * One list from the fieldtype's preload.
 *
 * @return array<array-key, mixed>
 */
function schemaTypePreloaded(SchemaType $fieldtype, string $key): array
{
    $value = $fieldtype->preload()[$key] ?? null;
    Assert::assertIsArray($value);

    return $value;
}

/**
 * The class name of each rule, or the rule itself when it is a string.
 *
 * @param  array<int, mixed>|string|null  $rules
 * @return list<mixed>
 */
function schemaTypeRuleNames(array|string|null $rules): array
{
    return array_values(array_map(static fn (mixed $rule): mixed => is_object($rule) ? $rule::class : $rule, (array) $rules));
}
