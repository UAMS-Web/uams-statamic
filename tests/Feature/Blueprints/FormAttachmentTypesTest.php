<?php

declare(strict_types=1);

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\UploadedFile;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Validator as FieldValidator;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The "Attach a file if needed" question of the Institutional Relations forms (#2530):
 * which files it accepts, and that it names them the way a visitor knows them. The
 * subject is a set of YAML files with no class to cover, so each test declares
 * `coversNothing()`.
 *
 * @command  php artisan test --compact tests/Feature/Blueprints/FormAttachmentTypesTest.php
 */
const FORM_ATTACHMENT_QUESTION = 'attach_a_file_if_needed';

const FORM_ATTACHMENT_FORMS = [
    'institutional_relations_proclamation_request',
    'institutional_relations_scheduling_request',
    'institutional_relations_uams_in_your_community',
];

/**
 * Load a form's blueprint.
 */
function formAttachmentBlueprint(string $form): Blueprint
{
    return mustBe(Blueprint::class, BlueprintFacade::find('forms.'.$form), $form.' blueprint');
}

/**
 * The errors the attachment question gives for one uploaded file.
 *
 * @return array<array-key, mixed>
 */
function formAttachmentErrors(string $form, UploadedFile $file): array
{
    $values = [FORM_ATTACHMENT_QUESTION => [$file]];
    $fields = mustBe(Fields::class, formAttachmentBlueprint($form)->fields()->addValues($values), 'the fields');
    $validator = mustBe(FieldValidator::class, $fields->validator(), 'the field validator');

    return mustBe(Validator::class, $validator->validator(), 'the validator')->errors()->get(FORM_ATTACHMENT_QUESTION);
}

it('accepts each file type it names', function (string $form, string $name, string $type): void {
    expect(formAttachmentErrors($form, UploadedFile::fake()->create($name, 10, $type)))->toBe([]);
})->with(FORM_ATTACHMENT_FORMS)->with([
    'PDF' => ['agenda.pdf', 'application/pdf'],
    'Word 97 to 2003' => ['agenda.doc', 'application/msword'],
    'Word' => ['agenda.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'JPEG' => ['agenda.jpg', 'image/jpeg'],
])->coversNothing();

it('refuses another type and names the accepted ones by extension', function (string $form): void {
    $errors = formAttachmentErrors($form, UploadedFile::fake()->create('agenda.png', 10, 'image/png'));

    expect($errors)->toHaveCount(1);
    expect(mustBeString($errors[0], 'error'))
        ->toContain('pdf, doc, docx, jpg, jpeg')
        ->not->toContain('application/');
})->with(FORM_ATTACHMENT_FORMS)->coversNothing();

it('names the accepted types before the visitor chooses a file', function (string $form): void {
    $field = mustBe(Field::class, formAttachmentBlueprint($form)->field(FORM_ATTACHMENT_QUESTION), 'attachment question');

    expect(mustBeString($field->get('instructions'), 'instructions'))
        ->toContain('PDF')
        ->toContain('Word')
        ->toContain('JPEG');
})->with(FORM_ATTACHMENT_FORMS)->coversNothing();
