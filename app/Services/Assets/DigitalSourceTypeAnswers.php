<?php

declare(strict_types=1);

namespace App\Services\Assets;

/**
 * Answers the digital source type questions from the IPTC term embedded in an image.
 *
 * A term that could mean more than one answer gives none, so the editor is still asked.
 */
class DigitalSourceTypeAnswers
{
    /**
     * Retired terms and the ones that replaced them.
     *
     * @var array<string, string>
     */
    private const array RETIRED = [
        'digitalArt' => 'digitalCreation',
        'minorHumanEdits' => 'humanEdits',
    ];

    /**
     * The answers that only one term leads to.
     *
     * @var array<string, array<string, bool|string>>
     */
    private const array ANSWERS = [
        'digitalCapture' => [
            'is_composite' => false,
            'origin_type' => 'capture',
            'is_computational' => false,
            'is_screen_capture' => false,
            'has_gen_ai_edits' => false,
            'enhancement_type' => 'none',
        ],
        'negativeFilm' => [
            'is_composite' => false,
            'origin_type' => 'digitized',
            'digitized_medium' => 'negativeFilm',
            'has_gen_ai_edits' => false,
            'enhancement_type' => 'none',
        ],
        'positiveFilm' => [
            'is_composite' => false,
            'origin_type' => 'digitized',
            'digitized_medium' => 'positiveFilm',
            'has_gen_ai_edits' => false,
            'enhancement_type' => 'none',
        ],
        'print' => [
            'is_composite' => false,
            'origin_type' => 'digitized',
            'digitized_medium' => 'print',
            'has_gen_ai_edits' => false,
            'enhancement_type' => 'none',
        ],
        'digitalCreation' => [
            'is_composite' => false,
            'origin_type' => 'creation',
            'is_data_driven' => false,
            'has_gen_ai_edits' => false,
            'enhancement_type' => 'none',
        ],
        'trainedAlgorithmicMedia' => [
            'is_composite' => false,
            'origin_type' => 'algorithmic',
            'ai_type' => 'trainedAlgorithmicMedia',
            'has_gen_ai_edits' => false,
            'enhancement_type' => 'none',
        ],
        'compositeCapture' => ['is_composite' => true, 'composite_type' => 'compositeCapture'],
        'compositeSynthetic' => ['is_composite' => true, 'composite_type' => 'compositeSynthetic'],
        'composite' => ['is_composite' => true, 'composite_type' => 'composite'],
    ];

    /**
     * Answer the questions for a term.
     *
     * @param  string  $term  The IPTC term, such as `digitalCapture`.
     * @param  array<array-key, string>  $presets  The keys of the presets the field offers.
     * @return array<string, bool|string>|null Values for the field, or null when no answer is clear.
     */
    public function forTerm(string $term, array $presets): ?array
    {
        $term = self::RETIRED[$term] ?? $term;

        // A preset's key opens with its term
        $matches = array_values(array_filter(
            $presets,
            static fn (string $preset): bool => str_starts_with($preset, "{$term}_")
        ));

        // Prefer the preset, since it is what an editor would pick
        return \count($matches) === 1 ? ['preset' => $matches[0]] : self::ANSWERS[$term] ?? null;
    }
}
