<?php

declare(strict_types=1);

namespace App\Services\Seo;

use Statamic\Contracts\Entries\Collection;
use Statamic\Facades\Site;
use UAMSWeb\Aether\Seo\Canonical\CanonicalResolver;
use UAMSWeb\Aether\Seo\Canonical\CanonicalUrl;
use UAMSWeb\Aether\Shared\Contracts\DepartmentHubOrganizationLookup;

/**
 * Gives page 2 and later of a paginated listing its own canonical URL (#2591). The add-on
 * builds the canonical from the page's `permalink`, which carries no query string, so
 * without this every later page declares page 1. Registered on the `uams-web/aether-seo`
 * canonical URL after {@see SyndicationCanonical}; a stored override still wins.
 */
final class PaginatedCanonical implements CanonicalResolver
{
    /** The news listing templates. A term archive is known by its collection. */
    private const string POSTS_INDEX = 'posts/index';

    private const string DEPARTMENT_HUB = 'pages/department_hub';

    /**
     * The add-ons' archive templates, each with the query parameters that narrow its listing (#2597).
     * A `sort` counts only when it changes the order, so it is read by {@see isReordered()}.
     */
    private const array ARCHIVE_FILTERS = [
        'classifieds/index' => [],
        'clinical_expertise/index' => ['q'],
        'clinical_locations/index' => ['q', 'region', 'type'],
        'clinical_resources/index' => ['type', 'provider', 'q', 'location', 'expertise'],
    ];

    /** The `sort` values that give an archive an order other than its default. */
    private const array REORDERING_SORTS = [
        'clinical_locations/index' => ['title_desc'],
        'clinical_resources/index' => ['oldest', 'title_asc', 'title_desc'],
    ];

    /** The query parameters that narrow the posts listing to a different set of posts. */
    private const array LISTING_FILTERS = ['category', 'tag'];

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
     * Whether the page is a term archive, a news listing or an add-on's archive.
     *
     * @param  array<array-key, mixed>  $context  The page's Antlers context.
     */
    private function listsInPages(array $context): bool
    {
        $template = CanonicalUrl::value($context, 'current_template');
        if ($template === self::POSTS_INDEX) {
            return ! $this->isFiltered(self::LISTING_FILTERS);
        }

        if ($template === self::DEPARTMENT_HUB) {
            return ! $this->isHub() && ! $this->isFiltered(self::LISTING_FILTERS);
        }

        if (\is_string($template) && \array_key_exists($template, self::ARCHIVE_FILTERS)) {
            return ! $this->isFiltered(self::ARCHIVE_FILTERS[$template]) && ! $this->isReordered($template);
        }

        $collection = CanonicalUrl::value($context, 'collection');
        $archives = config('aether-seo.titles.archive_collections');

        return $collection instanceof Collection
            && \is_array($archives)
            && \array_key_exists($collection->handle(), $archives);
    }

    /**
     * Whether a listing is narrowed, so that its page 2 is not the permalink's page 2.
     *
     * @param  array<array-key, string>  $filters  The query parameters that narrow the listing.
     */
    private function isFiltered(array $filters): bool
    {
        return \array_any(
            $filters,
            static fn (string $filter): bool => ! \in_array(request()->query($filter), [null, ''], true)
        );
    }

    /**
     * Whether an archive is sorted differently from its default, so that its page 2 holds other entries.
     *
     * @param  string  $template  The archive template.
     */
    private function isReordered(string $template): bool
    {
        return \in_array(request()->query('sort'), self::REORDERING_SORTS[$template] ?? [], true);
    }

    /**
     * Whether the current site is a department hub, whose hub template lists nothing in pages.
     */
    private function isHub(): bool
    {
        $handle = Site::current()->handle();

        return app()->bound(DepartmentHubOrganizationLookup::class)
            && app(DepartmentHubOrganizationLookup::class)->organization(\is_string($handle) ? $handle : '') !== null;
    }
}
