<?php

declare(strict_types=1);

namespace App\Tags;

use Closure;
use Statamic\Assets\Asset;
use Studio1902\PeakTools\Tags\Picture;

/**
 * `{{ picture_with_alt }}`: the peak-tools `picture` tag with an `alt` parameter
 * that overrides the asset's own alt text (#340).
 *
 * The vendor tag reads `alt` only from the asset, so a per-placement override
 * (the Image set's `alt_override`) never reaches the rendered `<img>`. A
 * non-empty `alt` parameter is applied to a copy of the asset for the length of
 * the `<img>` build; without one, the asset's alt renders exactly as before.
 * The original asset is never modified.
 */
class PictureWithAlt extends Picture
{
    /**
     * The tag handle used in Antlers templates.
     *
     * @var string
     */
    protected static $handle = 'picture_with_alt';

    /**
     * Build the responsive `<img>` with the alt override applied.
     *
     * @param  Asset  $asset  The resolved image asset.
     * @return string The `<img>` markup.
     */
    #[\Override]
    protected function buildImgTag(Asset $asset): string
    {
        return $this->withWidth($asset, $this->withAltOverride($asset, fn (Asset $image): string => parent::buildImgTag($image)));
    }

    /**
     * Build the SVG / GIF passthrough `<img>` with the alt override applied.
     *
     * @param  Asset  $asset  The resolved image asset.
     * @return string The `<picture>` markup.
     */
    #[\Override]
    protected function buildSimpleImgTag(Asset $asset): string
    {
        return $this->withWidth($asset, $this->withAltOverride($asset, fn (Asset $image): string => parent::buildSimpleImgTag($image)));
    }

    /**
     * Print the `<img>` at the `width` parameter, with the height that keeps its proportions.
     *
     * The styles of the site already limit a picture to the width of its text and keep its
     * proportions, so only the two attributes change. The height follows the `aspect_ratio`
     * parameter when there is one, otherwise the asset's own proportions. A `width` that is
     * not a whole number above zero leaves the markup as the vendor tag built it
     * (UAMS-Web/uams-statamic#2978).
     *
     * @param  Asset  $asset  The resolved image asset.
     * @param  string  $html  The markup the vendor builder produced.
     * @return string The markup with the width and height attributes replaced.
     */
    private function withWidth(Asset $asset, string $html): string
    {
        // Accept only a whole number of pixels above zero
        $given = $this->params->get('width');
        // Equivalent when the fallback is -1: a zero and a -1 both fail the guard below.
        // owner: @joshdaugherty, review: 2027-02-02
        // @pest-mutate-ignore: DecrementInteger
        $width = is_int($given) || (is_string($given) && ctype_digit($given)) ? (int) $given : 0;
        if ($width < 1) {
            return $html;
        }

        // Follow the aspect ratio parameter, then the asset's own proportions
        $aspect = $this->params->get('aspect_ratio');
        $ratio = $this->parseAspectRatio(is_string($aspect) ? $aspect : null);
        if ($ratio === null && $asset->width() && $asset->height()) {
            $ratio = $asset->height() / $asset->width();
        }

        // Without any proportions there is no height to print, so keep the markup
        if ($ratio === null || $ratio <= 0) {
            return $html;
        }

        $height = max(1, (int) round($width * $ratio));

        // Replace the first attribute of each kind: the only `<img>` the builders print
        // Equivalent without the cast: preg_replace returns null only when a pattern fails to
        // compile or hits the backtrack limit, and both patterns are fixed and small.
        // owner: @joshdaugherty, review: 2027-02-02
        // @pest-mutate-ignore: RemoveStringCast
        return (string) preg_replace(
            ['/(\n\s*)width="\d+"/', '/(\n\s*)height="\d+"/'],
            ['${1}width="'.$width.'"', '${1}height="'.$height.'"'],
            $html,
            1,
        );
    }

    /**
     * Run an `<img>` builder against a copy of the asset carrying the override.
     *
     * @param  Asset  $asset  The resolved image asset.
     * @param  Closure(Asset): string  $build  The parent `<img>` builder.
     * @return string The builder's markup.
     */
    private function withAltOverride(Asset $asset, Closure $build): string
    {
        // Read the override, ignoring a missing or blank value
        $alt = $this->params->get('alt');

        // Render from the asset's own alt when no override is given
        if (! is_string($alt) || trim($alt) === '') {
            return $build($asset);
        }

        // Apply the override to a copy so the shared asset is left unchanged
        $copy = clone $asset;
        $copy->set('alt', $alt);

        return $build($copy);
    }
}
