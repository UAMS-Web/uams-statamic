<?php

declare(strict_types=1);

namespace App\Services\Seo;

use Statamic\Contracts\Entries\Collection;
use UAMSWeb\Aether\Seo\Canonical\CanonicalResolver;
use UAMSWeb\Aether\Seo\Canonical\CanonicalUrl;

/**
 * Gives page 2 and later of a paginated listing its own canonical URL (#2591). The add-on
 * builds the canonical from the page's `permalink`, which carries no query string, so
 * without this every later page declares page 1. Registered on the `uams-web/aether-seo`
 * canonical URL after {@see SyndicationCanonical}; a stored override still wins.
 */
final class PaginatedCanonical implements CanonicalResolver
{
    /** The templates that list posts in pages. A term archive is known by its collection. */
    private const array LISTING_TEMPLATES = ['posts/index', 'pages/department_hub'];

    /**
     * The page's own address with its page number.
     *
     * @param  array<array-key, mixed>  $context  The page's Antlers context.
     * @return string|null The numbered address, or null for page 1 and for a page that lists nothing in pages.
     */
    #[\Override]
    public function resolve(array $context): ?string
    {
        // Only a whole page number above 1 names another page
        $page = request()->query('page');
        if (! \is_string($page) || ! ctype_digit($page) || (int) $page < 2) {
            return null;
        }

        if (! $this->listsInPages($context)) {
            return null;
        }

        $url = CanonicalUrl::value($context, 'permalink');

        return \is_string($url) && $url !== '' ? $url.'?page='.(int) $page : null;
    }

    /**
     * Whether the page is a term archive or a news listing.
     *
     * @param  array<array-key, mixed>  $context  The page's Antlers context.
     */
    private function listsInPages(array $context): bool
    {
        if (\in_array(CanonicalUrl::value($context, 'current_template'), self::LISTING_TEMPLATES, true)) {
            return true;
        }

        $collection = CanonicalUrl::value($context, 'collection');
        $archives = config('aether-seo.titles.archive_collections');

        return $collection instanceof Collection
            && \is_array($archives)
            && \array_key_exists($collection->handle(), $archives);
    }
}
