<?php

declare(strict_types=1);

use Illuminate\Validation\Validator;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Validator as FieldsValidator;
use Tests\Support\FormsSubmodule;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The question about a previous proclamation on the proclamation request form
 * (#2520). The public form leaves a hidden question out of what it sends, so an
 * absent value stands for a question the visitor was not shown. The subject is a
 * YAML file and has no class to cover, so each test declares `coversNothing()`. The file is
 * in the private forms submodule (#2890), so the tests skip in a checkout without it.
 *
 * @command  php artisan test --compact tests/Feature/Blueprints/ProclamationRequestBlueprintTest.php
 */
const PREVIOUS_PROCLAMATION_QUERY = 'have_you_requested_a_proclamation_from_our_office_before';
const PREVIOUS_PROCLAMATION_DATE = 'date_of_previous_proclamation';

beforeEach(function (): void {
    FormsSubmodule::skipUnlessInitialized();
});

/**
 * Load the form's blueprint.
 */
function proclamationRequestBlueprint(): Blueprint
{
    return mustBe(
        Blueprint::class,
        BlueprintFacade::find('forms.institutional_relations_proclamation_request'),
        'proclamation request blueprint'
    );
}

/**
 * Whether a submission is refused because of the date question.
 *
 * @param  array<string, string>  $submitted
 */
function proclamationDateIsRefused(array $submitted): bool
{
    $fields = mustBe(Fields::class, proclamationRequestBlueprint()->fields()->addValues($submitted), 'the submitted fields');
    $fieldsValidator = mustBe(FieldsValidator::class, $fields->validator(), 'the validator of the fields');
    $validator = mustBe(Validator::class, $fieldsValidator->validator(), 'the validator of the submission');

    return $validator->errors()->has(PREVIOUS_PROCLAMATION_DATE);
}

it('asks for the date only after the visitor answers Yes', function (): void {
    $field = mustBe(Field::class, proclamationRequestBlueprint()->field(PREVIOUS_PROCLAMATION_DATE), 'date question');

    expect($field->get('if'))->toBe([PREVIOUS_PROCLAMATION_QUERY => 'equals Yes']);
})->coversNothing();

it('refuses the date question only when it was shown and left empty', function (array $submitted, bool $refused): void {
    /** @var array<string, string> $submitted */
    expect(proclamationDateIsRefused($submitted))->toBe($refused);
})->with([
    'No, date not shown' => [[PREVIOUS_PROCLAMATION_QUERY => 'No'], false],
    'Yes, date left empty' => [[PREVIOUS_PROCLAMATION_QUERY => 'Yes', PREVIOUS_PROCLAMATION_DATE => ''], true],
    'Yes, date given' => [[PREVIOUS_PROCLAMATION_QUERY => 'Yes', PREVIOUS_PROCLAMATION_DATE => '2026-05-01'], false],
])->coversNothing();
