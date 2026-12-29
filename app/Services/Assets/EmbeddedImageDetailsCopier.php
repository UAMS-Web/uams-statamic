<?php

declare(strict_types=1);

namespace App\Services\Assets;

use App\Support\Statamic\Assets\Images\AugmentedAsset;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Statamic\Assets\Asset;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fieldtypes\Group;
use Statamic\Support\Arr;
use Throwable;

/**
 * Works out which of an image's empty fields its embedded details can fill.
 *
 * It changes nothing itself. A field that already has a value is never part of the answer.
 *
 * @phpstan-import-type Details from EmbeddedImageDetailsReader
 */
class EmbeddedImageDetailsCopier
{
    /**
     * Fields that take a detail as it is, with the detail's name.
     *
     * @var array<string, string>
     */
    private const array FIELDS = [
        'caption' => 'description',
        'extended_description' => 'extended_description',
        'credit_line' => 'credit_line',
        'image_source' => 'source',
        'copyright_notice' => 'copyright_notice',
        'usage_terms' => 'usage_terms',
        'license_url' => 'license_url',
        'licensor_url' => 'licensor_url',
        'other_restrictions' => 'other_restrictions',
        'data_mining' => 'data_mining',
        'ai_system' => 'ai_system',
        'ai_system_version' => 'ai_system_version',
        'date_taken' => 'date_taken',
        'coordinates' => 'coordinates',
        'keywords' => 'keywords',
        'stock_photo_number' => 'stock_photo_number',
        'people_shown' => 'people_shown',
        'model_ages' => 'model_ages',
        'model_information' => 'model_information',
        'minor_age' => 'minor_age',
        'model_release_status' => 'model_release_status',
        'model_release_numbers' => 'model_release_numbers',
        'property_release_status' => 'property_release_status',
        'property_release_numbers' => 'property_release_numbers',
        'artwork' => 'artwork',
    ];

    /**
     * Text fields that take a list of names, with the detail's name.
     *
     * @var array<string, string>
     */
    private const array NAME_FIELDS = [
        'creator' => 'creators',
        'copyright_owner' => 'copyright_owners',
        'licensor' => 'licensors',
        'supplier' => 'suppliers',
    ];

    /**
     * Create the copier with its reader and matchers.
     *
     * @param  EmbeddedImageDetailsReader  $reader  Reads the details from the embedded blocks.
     * @param  GeographicLocationMatcher  $locations  Finds the location a place names.
     * @param  DigitalSourceTypeAnswers  $sourceTypes  Answers the digital source type questions.
     */
    public function __construct(
        private readonly EmbeddedImageDetailsReader $reader,
        private readonly GeographicLocationMatcher $locations,
        private readonly DigitalSourceTypeAnswers $sourceTypes
    ) {}

    /**
     * Whether an asset's container has the fields for embedded details.
     *
     * @param  Asset  $asset  The asset to check.
     */
    public function covers(Asset $asset): bool
    {
        return \in_array($asset->container()->handle(), AugmentedAsset::CONTAINERS, true);
    }

    /**
     * Get a value for each empty field that the image's embedded details can fill.
     *
     * It never throws. A file that cannot be read gives no values, and a warning is logged.
     *
     * @param  Asset  $asset  An image in one of the image containers. Any other asset gives no values.
     * @return array<string, mixed> The values by field handle, ready to set on the asset.
     */
    public function updatesFor(Asset $asset): array
    {
        if (! $this->covers($asset)) {
            return [];
        }

        try {
            $details = $this->reader->read($this->blocksOf($asset));

            return array_filter(
                array_map(self::safeText(...), $this->values($details, $asset)),
                fn (mixed $value, string $handle): bool => ! self::isBlank($value) && self::isBlank($asset->get($handle)),
                ARRAY_FILTER_USE_BOTH
            );
        } catch (Throwable $throwable) {
            // Name the asset, so its details can be filled in by hand
            Log::warning('The details embedded in an image could not be copied.', [
                'asset' => $asset->id(),
                'error' => $throwable->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Whether a field's value counts as empty. False is an answer, so it does not.
     *
     * @param  mixed  $value  The stored value.
     */
    public static function isBlank(mixed $value): bool
    {
        // A group is empty when everything in it is
        if (\is_array($value)) {
            return array_all($value, self::isBlank(...));
        }

        return $value === null || (\is_string($value) && trim($value) === '');
    }

    /**
     * Make text from a file safe to print, since anyone can write anything into a file.
     *
     * Some templates print these fields without escaping them. Tags go, and a straight double
     * quote, which could end an HTML attribute, becomes a curly one.
     *
     * @param  mixed  $value  The text, or a list or group that contains text. Anything else is returned as it is.
     */
    public static function safeText(mixed $value): mixed
    {
        if (\is_array($value)) {
            return array_map(self::safeText(...), $value);
        }

        if (! \is_string($value)) {
            return $value;
        }

        return trim((string) preg_replace(
            [
                // Control characters, except a tab and line breaks
                '/[^\P{Cc}\t\r\n]/u',
                // Tags, but not a lone sign, as in "temperature < 40"
                '~<[a-z/!?][^>]*>~iu',
                // What is left of a tag that was split or never closed
                '~<(?=[a-z/!?])~iu',
                // An opening quote, then every other one
                '/(?<![^\s(\[])"/u',
                '/"/u',
            ],
            ['', '', '< ', '“', '”'],
            $value
        ));
    }

    /**
     * Turn the details into field values, whether or not the fields are empty.
     *
     * @param  Details  $details  The details embedded in the image.
     * @param  Asset  $asset  The image.
     * @return array<string, mixed>
     */
    private function values(array $details, Asset $asset): array
    {
        // A headline can stand in for the title, but it does not describe the image
        $values = ['title' => $details['title'] ?? $details['headline'] ?? null];

        foreach (self::FIELDS as $handle => $detail) {
            $values[$handle] = $details[$detail] ?? null;
        }

        foreach (self::NAME_FIELDS as $handle => $detail) {
            $values[$handle] = implode(', ', $details[$detail] ?? []);
        }

        // Leave out a link that is not a web page
        foreach (['license_url', 'licensor_url'] as $handle) {
            if (! Str::isUrl($values[$handle] ?? null, ['http', 'https'])) {
                $values[$handle] = null;
            }
        }

        // Leave out a code the field does not offer
        foreach (['data_mining', 'minor_age', 'model_release_status', 'property_release_status'] as $handle) {
            if (! \in_array($values[$handle] ?? null, $this->options($this->field($asset, $handle)), true)) {
                $values[$handle] = null;
            }
        }

        $values['geographic_location'] = $this->locations->match(
            $details['city'] ?? null,
            $details['state'] ?? null,
            $details['country'] ?? null
        );

        // The presets differ between photos and portraits, so read them from the image's own field
        if (isset($details['digital_source_type'])) {
            $group = $this->field($asset, 'digital_source_type')?->fieldtype();
            $questions = $group instanceof Group ? $group->fields() : null;
            $preset = $questions instanceof Fields ? $questions->get('preset') : null;
            $values['digital_source_type'] = $this->sourceTypes->forTerm(
                $details['digital_source_type'],
                $this->options($preset instanceof Field ? $preset : null)
            );
        }

        // An editor may have marked the image as needing no alt text
        if ($asset->get('exempt_from_alt') !== true) {
            $values['alt'] = $details['alt_text'] ?? $details['title'] ?? null;

            // The alt field shows only once this question is answered
            if ($values['alt'] !== null) {
                $values['exempt_from_alt'] = false;
            }
        }

        return $values;
    }

    /**
     * A field of the image's blueprint, or null when it has none by that handle.
     *
     * @param  Asset  $asset  The image.
     * @param  string  $handle  The field's handle.
     */
    private function field(Asset $asset, string $handle): ?Field
    {
        $field = $asset->blueprint()->field($handle);

        return $field instanceof Field ? $field : null;
    }

    /**
     * The keys a select field offers.
     *
     * @param  Field|null  $field  The field, or null when the blueprint has none.
     * @return list<string>
     */
    private function options(?Field $field): array
    {
        return array_values(array_filter(Arr::pluck(Arr::wrap($field?->get('options')), 'key'), \is_string(...)));
    }

    /**
     * Read the blocks embedded in an asset's stored file.
     *
     * @param  Asset  $asset  The image.
     */
    private function blocksOf(Asset $asset): EmbeddedMetadataBlocks
    {
        $stream = $asset->stream();

        // Report a stored file that cannot be opened
        if (! \is_resource($stream)) {
            throw new RuntimeException('The stored file could not be read.');
        }

        // Work on a local copy, since the container can be on a remote disk
        $copy = tempnam(sys_get_temp_dir(), 'image-details-');

        try {
            if ($copy === false || file_put_contents($copy, $stream) === false) {
                throw new RuntimeException('The stored file could not be copied.');
            }

            return EmbeddedMetadataBlocks::fromFile($copy);
        } finally {
            fclose($stream);

            if ($copy !== false) {
                File::delete($copy);
            }
        }
    }
}
