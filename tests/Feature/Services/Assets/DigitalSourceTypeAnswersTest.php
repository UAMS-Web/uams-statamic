<?php

declare(strict_types=1);

use App\Services\Assets\DigitalSourceTypeAnswers;

covers(DigitalSourceTypeAnswers::class);

/**
 * Each term answers every question the form shows for it, a "no" included, so that an editor
 * sees the answers and does not take an unset one for a question still open.
 *
 * @command  php artisan test --compact tests/Feature/Services/Assets/DigitalSourceTypeAnswersTest.php
 */
it('answers every question a term settles', function (string $term, array $expected): void {
    expect((new DigitalSourceTypeAnswers)->forTerm($term, []))->toBe($expected);
})->with([
    'a digital photograph' => ['digitalCapture', [
        'is_composite' => false,
        'origin_type' => 'capture',
        'is_computational' => false,
        'is_screen_capture' => false,
        'has_gen_ai_edits' => false,
        'enhancement_type' => 'none',
    ]],
    'a scanned negative' => ['negativeFilm', [
        'is_composite' => false,
        'origin_type' => 'digitized',
        'digitized_medium' => 'negativeFilm',
        'has_gen_ai_edits' => false,
        'enhancement_type' => 'none',
    ]],
    'a scanned slide' => ['positiveFilm', [
        'is_composite' => false,
        'origin_type' => 'digitized',
        'digitized_medium' => 'positiveFilm',
        'has_gen_ai_edits' => false,
        'enhancement_type' => 'none',
    ]],
    'a scanned print' => ['print', [
        'is_composite' => false,
        'origin_type' => 'digitized',
        'digitized_medium' => 'print',
        'has_gen_ai_edits' => false,
        'enhancement_type' => 'none',
    ]],
    'a digital drawing' => ['digitalCreation', [
        'is_composite' => false,
        'origin_type' => 'creation',
        'is_data_driven' => false,
        'has_gen_ai_edits' => false,
        'enhancement_type' => 'none',
    ]],
    'an image made by AI' => ['trainedAlgorithmicMedia', [
        'is_composite' => false,
        'origin_type' => 'algorithmic',
        'ai_type' => 'trainedAlgorithmicMedia',
        'has_gen_ai_edits' => false,
        'enhancement_type' => 'none',
    ]],
]);
