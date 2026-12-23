<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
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
 * Locks the UAMS-Web/uams-statamic#2287 CIP code fields on the `fields_of_study` term
 * blueprint: a required yes/no question, and a code field shown only on a yes,
 * required when shown and written as a six-digit CIP code (`##.####`, the format
 * the National Center for Education Statistics CIP 2020 site gives for the
 * six-digit level). The pattern follows
 * `official_website_query` and `official_website` on the `certifications` term.
 *
 * @command  php artisan test --compact tests/Feature/Blueprints/FieldOfStudyCipCodeBlueprintTest.php
 */

/**
 * Resolve a field on the `fields_of_study` term blueprint by handle.
 */
function fieldOfStudyBlueprintField(string $handle): Field
{
    $blueprint = mustBe(BlueprintContract::class, Blueprint::find('taxonomies.fields_of_study.field_of_study'), 'the fields_of_study term blueprint');

    return mustBe(Field::class, $blueprint->field($handle), "the {$handle} field");
}

/**
 * Whether the `cip_code` field's own rules accept a value.
 */
function cipCodeAccepts(string $value): bool
{
    $rules = mustBeArray(fieldOfStudyBlueprintField('cip_code')->rules(), 'the cip_code rules');

    return Validator::make(['cip_code' => $value], $rules)->passes();
}

it('asks a required yes or no question about the CIP code', function (): void {
    $field = fieldOfStudyBlueprintField('cip_code_query');

    expect($field->type())->toBe('true_false')
        ->and($field->display())->toBe('Does this field of study have a U.S. Department of Education Classification of Instructional Programs (CIP) code?')
        ->and($field->get('validate'))->toBe(['required']);
})->coversNothing();

it('shows the CIP code only on a yes, and requires it when shown', function (): void {
    $field = fieldOfStudyBlueprintField('cip_code');

    expect($field->type())->toBe('text')
        ->and($field->display())->toBe('CIP Code')
        ->and($field->get('if'))->toBe(['cip_code_query' => 'equals true'])
        ->and($field->get('validate'))->toContain('required', 'sometimes');
})->coversNothing();

it('places the two fields after the subject matter, question first', function (): void {
    $blueprint = mustBe(BlueprintContract::class, Blueprint::find('taxonomies.fields_of_study.field_of_study'), 'the fields_of_study term blueprint');
    $handles = $blueprint->fields()->all()->keys()->all();

    expect(array_slice($handles, (int) array_search('subject_matter', $handles, true), 3))
        ->toBe(['subject_matter', 'cip_code_query', 'cip_code']);
})->coversNothing();

it('accepts a six-digit CIP code', function (): void {
    expect(cipCodeAccepts('14.0501'))->toBeTrue();
})->coversNothing();

it('rejects a value that is not a six-digit CIP code', function (string $value): void {
    expect(cipCodeAccepts($value))->toBeFalse();
})->with([
    'four-digit level' => '14.05',
    'no period' => '140501',
    'seven digits' => '14.05011',
    'trailing newline' => "14.0501\n",
])->coversNothing();

describe('an existing term in the Control Panel', function (): void {
    beforeEach(function (): void {
        $term = Term::find('fields_of_study::accounting');

        // Skip without the content submodule, and fail when it is present
        if (! $term instanceof LocalizedTerm) {
            ContentSubmodule::reportMissing('the fields_of_study::accounting term');
        }

        $this->term = $term;
    });

    it('asks the unanswered question on save, and nothing else', function (): void {
        // Clear the stored answer, since content carries one for this term (UAMS-Web/uams-statamic#2295)
        expect(TermSaveValidation::rejectedFields(mustBe(LocalizedTerm::class, $this->term, 'the accounting term'), [
            'cip_code_query' => null,
            'cip_code' => null,
        ]))->toBe(['cip_code_query']);
    })->coversNothing();

    it('saves as stored, with the answer and code content carries', function (): void {
        expect(TermSaveValidation::rejectedFields(mustBe(LocalizedTerm::class, $this->term, 'the accounting term')))
            ->toBe([]);
    })->coversNothing();

    it('saves once the question is answered', function (bool $answer, ?string $code): void {
        expect(TermSaveValidation::rejectedFields(mustBe(LocalizedTerm::class, $this->term, 'the accounting term'), [
            'cip_code_query' => $answer,
            'cip_code' => $code,
        ]))->toBe([]);
    })->with([
        'no' => [false, null],
        'yes, with a code' => [true, '52.0301'],
    ])->coversNothing();

    it('rejects a yes without a valid code', function (?string $code): void {
        expect(TermSaveValidation::rejectedFields(mustBe(LocalizedTerm::class, $this->term, 'the accounting term'), [
            'cip_code_query' => true,
            'cip_code' => $code,
        ]))->toBe(['cip_code']);
    })->with([
        'no code' => [null],
        'four-digit level' => ['52.03'],
    ])->coversNothing();
});
