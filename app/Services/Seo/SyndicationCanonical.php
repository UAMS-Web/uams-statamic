<?php

declare(strict_types=1);

namespace App\Services\Seo;

use UAMSWeb\Aether\Seo\Canonical\CanonicalResolver;
use UAMSWeb\Aether\Seo\Canonical\CanonicalUrl;

/**
 * Points a syndicated clinical resource's canonical URL at its external source
 * (UAMS-Web/uams-statamic-archive#1099). With `syndication_query` on and a `syndication_url` set,
 * the content lives at that URL, so it is authoritative whatever the localization,
 * mirroring the WordPress `seopress_titles_canonical` filter. Registered on the
 * `uams-web/aether-seo` canonical URL, which escapes what it renders (UAMS-Web/uams-statamic#2323).
 */
final class SyndicationCanonical implements CanonicalResolver
{
    /**
     * The syndication URL of a syndicated page.
     *
     * @param  array<array-key, mixed>  $context  The page's Antlers context.
     * @return string|null The syndication URL, or null when the page is not syndicated.
     */
    #[\Override]
    public function resolve(array $context): ?string
    {
        // Only a page with syndication on names its external source
        if (! CanonicalUrl::value($context, 'syndication_query')) {
            return null;
        }

        $url = CanonicalUrl::value($context, 'syndication_url');

        return is_string($url) && trim($url) !== '' ? trim($url) : null;
    }
}
