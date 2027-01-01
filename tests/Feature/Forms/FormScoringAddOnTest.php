<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Statamic\Facades\Blueprint;
use Statamic\Fields\BlueprintRepository;
use Tests\TestCase;

use function Pest\Laravel\post;
use function Pest\Laravel\withServerVariables;

/**
 * Proves quiz and survey forms still work on this site now that scoring, the
 * `quiz` and `survey` tags, and the `quiz` and `likert_scale` fieldtypes come from
 * the `uams-web/aether-form-settings` add-on (#264).
 *
 * The behavior itself is tested in the add-on's own suite. These tests only prove
 * that the installed add-on works through this site's own form pipeline: the
 * submit route, the confirmation message, and the public form partial.
 *
 * @command  php artisan test --compact tests/Feature/Forms/FormScoringAddOnTest.php
 */
uses(TestCase::class);

$formScoringFormsDir = '';

beforeEach(function () use (&$formScoringFormsDir): void {
    // A unique IP per test keeps each submission in its own form-submit rate-limit bucket
    withServerVariables(['REMOTE_ADDR' => '203.0.'.random_int(0, 255).'.'.random_int(1, 254)]);

    // Point form definitions at a throwaway directory
    $formScoringFormsDir = storage_path('framework/testing/forms-'.uniqid('', true));
    File::ensureDirectoryExists($formScoringFormsDir);
    Config::set('statamic.forms.forms', $formScoringFormsDir);
});

afterEach(function () use (&$formScoringFormsDir): void {
    // Remove the throwaway forms directory
    if ($formScoringFormsDir !== '' && File::isDirectory($formScoringFormsDir)) {
        File::deleteDirectory($formScoringFormsDir);
    }
});

/**
 * Save a form with the given fields and a message confirmation.
 *
 * @param  array<string, array<string, mixed>>  $fields  The form's fields, by handle.
 * @param  string  $message  The confirmation message.
 * @param  list<array<string, mixed>>  $additional  The additional confirmations.
 */
function saveFormScoringForm(string $handle, array $fields, string $message = '', array $additional = []): void
{
    app(BlueprintRepository::class)->setFallback('forms.'.$handle, fn () => Blueprint::makeFromFields($fields));

    $form = makeForm($handle);
    $form->title('Scoring probe');
    // Keep submissions out of storage/forms
    $form->store(false);
    $form->set('confirmation_settings_default', [
        'confirmation_type' => 'message',
        'confirmation_message' => $message,
    ]);
    $form->set('confirmation_additional', $additional);
    $form->save();
}

/**
 * A quiz question with one correct answer.
 *
 * @return array<string, mixed>
 */
function formScoringQuizField(): array
{
    return [
        'type' => 'quiz',
        'display' => 'Capital of France?',
        'question_fieldtype' => 'radio',
        'options' => [
            ['label' => 'Paris', 'is_correct' => true, 'answer_explanation' => 'Seat of government since 1944'],
            ['label' => 'London', 'is_correct' => false],
        ],
    ];
}

/**
 * A five-point satisfaction question.
 *
 * @return array<string, mixed>
 */
function formScoringLikertField(): array
{
    return [
        'type' => 'likert_scale',
        'display' => 'How satisfied are you?',
        'scale_type' => 'satisfaction',
        'number_of_points' => 5,
    ];
}

/**
 * Render a form through the partial the site's public pages use.
 */
function renderFormScoringForm(string $handle): string
{
    $viewsDir = storage_path('framework/testing/views-'.uniqid('', true));
    File::ensureDirectoryExists($viewsDir);
    View::addNamespace('form_scoring_test', $viewsDir);
    File::put(
        $viewsDir.'/form.antlers.html',
        '{{ form:create handle="'.$handle.'" }}{{ partial:vendor/statamic/forms/fields }}{{ /form:create }}',
    );

    $html = (string) View::make('form_scoring_test::form')->render();

    File::deleteDirectory($viewsDir);

    return $html;
}

it('scores a quiz submission and renders its results in the confirmation', function (): void {
    $handle = 'quiz_scoring_'.str_replace('.', '', uniqid('', true));
    saveFormScoringForm(
        $handle,
        ['q1' => formScoringQuizField()],
        'You scored {{ quiz:score }}/1 ({{ quiz:percent }}%). {{ quiz }}',
    );

    post('/!/forms/'.$handle, ['q1' => 'Paris'])->assertSessionHasNoErrors();

    $message = mustBeString(session('form.'.$handle.'.success'), 'confirmation message');
    expect($message)->toStartWith('You scored 1/1 (100%).')
        ->and($message)->toContain('Capital of France?')
        ->and($message)->toContain('Paris');
});

it('renders the results of a survey submission in the confirmation', function (): void {
    $handle = 'survey_scoring_'.str_replace('.', '', uniqid('', true));
    saveFormScoringForm(
        $handle,
        ['q1' => formScoringLikertField()],
        'Your survey score: {{ survey:score }}. {{ survey }}',
    );

    post('/!/forms/'.$handle, ['q1' => '4'])->assertSessionHasNoErrors();

    $message = mustBeString(session('form.'.$handle.'.success'), 'confirmation message');
    expect($message)->toStartWith('Your survey score: 4.')
        ->and($message)->toContain('How satisfied are you?');
});

it('renders the quiz and likert_scale fieldtypes on a public form', function (): void {
    $handle = 'scoring_public_'.str_replace('.', '', uniqid('', true));
    saveFormScoringForm($handle, [
        'q1' => formScoringQuizField(),
        'q2' => formScoringLikertField(),
    ]);

    $html = renderFormScoringForm($handle);

    // The quiz draws its two answers by label, without the answer key: the raw grid would
    // carry list indices as values and could print the explanation
    expect($html)->toContain('name="q1"')
        ->and($html)->toContain('value="Paris"')
        ->and($html)->toContain('value="London"')
        ->and($html)->not->toContain('value="0"')
        ->and($html)->not->toContain('Seat of government');

    // The scale draws its five points as radios, not the text input of the fallback view
    expect($html)->toContain('name="q2"')
        ->and($html)->toContain('Very Satisfied')
        ->and(substr_count($html, 'type="radio"'))->toBe(7);
});

/**
 * Submit a nine-question screening form, 0 to 3 points a question, and return its message.
 *
 * The form holds one message per score range, as an imported screener does, and a default one.
 *
 * @param  array<string, string>  $answers  The submitted answers, by question handle.
 */
function submitFormScoringScreener(array $answers): string
{
    $handle = 'screener_'.str_replace('.', '', uniqid('', true));
    $question = [
        'type' => 'quiz',
        'display' => 'How often?',
        'question_fieldtype' => 'radio',
        'weighted_score_query' => true,
        'options' => [
            ['label' => 'Never', 'weighted_score' => 0],
            ['label' => 'Some days', 'weighted_score' => 1],
            ['label' => 'Most days', 'weighted_score' => 2],
            ['label' => 'Every day', 'weighted_score' => 3],
        ],
    ];
    $fields = [];

    foreach (range(1, 9) as $number) {
        $fields['q'.$number] = $question;
    }

    $confirmation = fn (array $conditions, string $message): array => [
        'conditional_logic' => ['if' => ['quiz_score' => $conditions]],
        'confirmation_settings' => ['confirmation_type' => 'message', 'confirmation_message' => $message],
    ];

    saveFormScoringForm($handle, $fields, 'Thank you', [
        $confirmation(['< 5'], 'Range 1'),
        $confirmation(['> 4', '< 10'], 'Range 2'),
        $confirmation(['> 9', '< 15'], 'Range 3'),
        $confirmation(['> 14', '< 20'], 'Range 4'),
        $confirmation(['> 19'], 'Range 5'),
    ]);

    post('/!/forms/'.$handle, $answers)->assertSessionHasNoErrors();

    return mustBeString(session('form.'.$handle.'.success'), 'confirmation message');
}

it('shows a screening form\'s message for the score', function (int $score, string $message): void {
    $answers = [];

    // Spread the score over the questions, three points at most on each
    foreach (range(0, 8) as $index) {
        $points = max(0, min(3, $score - 3 * $index));
        $answers['q'.($index + 1)] = ['Never', 'Some days', 'Most days', 'Every day'][$points];
    }

    expect(submitFormScoringScreener($answers))->toBe($message);
})->with([
    'lowest of range 1' => [0, 'Range 1'],
    'highest of range 1' => [4, 'Range 1'],
    'lowest of range 2' => [5, 'Range 2'],
    'highest of range 2' => [9, 'Range 2'],
    'lowest of range 3' => [10, 'Range 3'],
    'highest of range 3' => [14, 'Range 3'],
    'lowest of range 4' => [15, 'Range 4'],
    'highest of range 4' => [19, 'Range 4'],
    'lowest of range 5' => [20, 'Range 5'],
    'highest of range 5' => [27, 'Range 5'],
]);

it('shows the default message for a screening form without an answer', function (): void {
    expect(submitFormScoringScreener([]))->toBe('Thank you');
});
