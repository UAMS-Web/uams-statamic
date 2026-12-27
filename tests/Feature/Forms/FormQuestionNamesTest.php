<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Statamic\Facades\Blueprint;
use Statamic\Fields\BlueprintRepository;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Every question on a public form names the input or inputs that answer it (WCAG 1.3.1).
 *
 * A field with one input is named by a `<label for>`. A field with several has no input whose
 * id is the field's own, so its wrapper is a group named by the question instead.
 *
 * Each test is marked `coversNothing()`: its subject is a template, not a class.
 *
 * @command php artisan test --compact tests/Feature/Forms/FormQuestionNamesTest.php
 */
const FORM_QUESTION_NAMES_HANDLE = 'form_question_names';

$formQuestionNamesDir = '';

/**
 * Render a form with one field through the real form:create pipeline.
 *
 * @param  array<string, mixed>  $config  The field's config.
 * @return string The form's HTML.
 */
function renderFormQuestion(array $config): string
{
    app(BlueprintRepository::class)->setFallback(
        'forms.'.FORM_QUESTION_NAMES_HANDLE,
        fn () => Blueprint::makeFromFields(['answer' => ['display' => 'The question', ...$config]]),
    );
    $form = makeForm(FORM_QUESTION_NAMES_HANDLE);
    $form->title('Form Question Names');
    $form->save();

    $viewsDir = storage_path('framework/testing/views-'.uniqid('', true));
    File::ensureDirectoryExists($viewsDir);
    View::addNamespace('form_question_names_test', $viewsDir);
    File::put(
        $viewsDir.'/form.antlers.html',
        '{{ form:create handle="'.FORM_QUESTION_NAMES_HANDLE.'" js="alpine_csp" }}'
        .'{{ partial:vendor/statamic/forms/fields }}'
        .'{{ /form:create }}',
    );

    $html = (string) View::make('form_question_names_test::form')->render();

    File::deleteDirectory($viewsDir);

    return $html;
}

/**
 * The values an attribute has across the HTML.
 *
 * @param  string  $html  The HTML to read.
 * @param  string  $attribute  The attribute's name.
 * @return list<string> The values, in order.
 */
function formQuestionAttributes(string $html, string $attribute): array
{
    preg_match_all('/\s'.preg_quote($attribute, '/').'="([^"]*)"/', $html, $matches);

    return $matches[1];
}

beforeEach(function () use (&$formQuestionNamesDir): void {
    $formQuestionNamesDir = storage_path('framework/testing/forms-'.uniqid('', true));
    File::ensureDirectoryExists($formQuestionNamesDir);
    Config::set('statamic.forms.forms', $formQuestionNamesDir);
});

afterEach(function () use (&$formQuestionNamesDir): void {
    foreach ([$formQuestionNamesDir, storage_path('forms/'.FORM_QUESTION_NAMES_HANDLE)] as $dir) {
        if ($dir !== '' && File::isDirectory($dir)) {
            File::deleteDirectory($dir);
        }
    }
});

it('names a field with several inputs as a group', function (array $config): void {
    /** @var array<string, mixed> $config */
    $html = renderFormQuestion($config);

    // Expect one group, named by the element that holds the question
    expect(preg_match('/<div class="form-group" role="group" aria-labelledby="([^"]+)">/', $html, $group))->toBe(1)
        ->and($html)->toMatch('/<span id="'.preg_quote($group[1] ?? '', '/').'"[^>]*>\s*The question\b/');

    // Expect no label left pointing at an input that is not there
    expect(array_diff(formQuestionAttributes($html, 'for'), formQuestionAttributes($html, 'id')))->toBe([]);
})->with([
    'radio' => [['type' => 'radio', 'options' => ['yes' => 'Yes', 'no' => 'No']]],
    'checkboxes' => [['type' => 'checkboxes', 'options' => ['yes' => 'Yes', 'no' => 'No']]],
    'address' => [['type' => 'address']],
    'name' => [['type' => 'name']],
    'person name' => [['type' => 'person_name']],
    'text and phonetic pair' => [['type' => 'text_phonetic_pair']],
    'date range' => [['type' => 'date', 'mode' => 'range']],
    'partial date' => [['type' => 'partial_date']],
    'list' => [['type' => 'list']],
    'signature' => [['type' => 'signature']],
    'single product' => [['type' => 'product', 'selection_type' => 'single', 'price' => 10]],
    'option as radio buttons' => [['type' => 'option', 'input_type' => 'radio', 'options' => [['key' => 'a', 'label' => 'A', 'price' => 1]]]],
    'option as checkboxes' => [['type' => 'option', 'input_type' => 'checkbox', 'options' => [['key' => 'a', 'label' => 'A', 'price' => 1]]]],
])->coversNothing();

it('names a field with one input by its label', function (array $config): void {
    /** @var array<string, mixed> $config */
    $html = renderFormQuestion($config);

    // Expect the label that holds the question to point at the field's own input
    expect(preg_match('/<label for="([^"]+)" class="font-weight-bold">\s*The question\b/', $html, $label))->toBe(1)
        ->and(formQuestionAttributes($html, 'id'))->toContain($label[1] ?? '')
        ->and($html)->not->toContain('role="group"');
})->with([
    'text' => [['type' => 'text']],
    'textarea' => [['type' => 'textarea']],
    'select' => [['type' => 'select', 'options' => ['yes' => 'Yes', 'no' => 'No']]],
    'toggle' => [['type' => 'toggle']],
    'single date' => [['type' => 'date', 'mode' => 'single']],
    'option as a select list' => [['type' => 'option', 'input_type' => 'select', 'options' => [['key' => 'a', 'label' => 'A', 'price' => 1]]]],
    'product with a choice' => [['type' => 'product', 'selection_type' => 'multiple', 'options' => [['key' => 'a', 'label' => 'A', 'price' => 1]]]],
])->coversNothing();

it('groups the choices of a quiz question and the rows of a Likert scale', function (array $config): void {
    /** @var array<string, mixed> $config */
    expect(renderFormQuestion($config))->toMatch('/<div class="form-group" role="group" aria-labelledby="([^"]+)">\s*<span id="\1"/');
})->with([
    'quiz' => [['type' => 'quiz', 'options' => []]],
    'Likert scale with rows' => [['type' => 'likert_scale', 'enable_multiple_rows' => true, 'multiple_rows' => ['Care', 'Comfort']]],
])->coversNothing();

it('leaves a single-row Likert scale to name its own radio group, so its question is read once', function (): void {
    $html = renderFormQuestion(['type' => 'likert_scale']);

    expect($html)->toContain('role="radiogroup" aria-label="The question"')
        ->not->toContain('role="group"')
        ->and(array_diff(formQuestionAttributes($html, 'for'), formQuestionAttributes($html, 'id')))->toBe([]);
})->coversNothing();
