<?php

declare(strict_types=1);

namespace App\Services\Seo;

use Statamic\Entries\Collection;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Sites\Site as SiteModel;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\Clinical\Scopes\FadBlockChoices;
use UAMSWeb\Aether\Clinical\Support\Providers\ProviderListFilter;
use UAMSWeb\Aether\Seo\Canonical\CanonicalResolver;
use UAMSWeb\Aether\Seo\Canonical\CanonicalUrl;
use UAMSWeb\Aether\Shared\Contracts\DepartmentHubOrganizationLookup;

/**
 * Gives page 2 and later of a paginated listing its own canonical URL (#2591). The add-on
 * builds the canonical from the page's `permalink`, which carries no query string, so
 * without this every later page declares page 1. Registered on the `uams-web/aether-seo`
 * canonical URL after the one `aether-clinical` adds for syndicated resources; a stored override still wins.
 */
final class PaginatedCanonical implements CanonicalResolver
{
    /** The news listing templates. A term archive is known by its collection. */
    private const string POSTS_INDEX = 'posts/index';

    private const string DEPARTMENT_HUB = 'pages/department_hub';

    private const string LOCATIONS_BLOCK = 'uamsweb_block_fad_locations';

    /** The cards a page of the locations directory block holds, as `aether-clinical` renders it. */
    private const int LOCATIONS_PER_PAGE = 12;

    /**
     * The add-ons' archive templates, each with the query parameters that narrow its listing (#2597).
     * A `sort` counts only when it changes the order, so it is read by {@see isReordered()}.
     */
    private const array ARCHIVE_FILTERS = [
        'classifieds/index' => [],
        'clinical_expertise/index' => ['q'],
        'clinical_locations/index' => ['q', 'region', 'type', 'expertise'],
        'clinical_resources/index' => ['type', 'provider', 'q', 'location', 'expertise', 'condition', 'treatment'],
        'people/provider/index' => ['q', 'alpha', ...ProviderListFilter::KEYS],
    ];

    /** The `sort` values that give an archive an order other than its default. */
    private const array REORDERING_SORTS = [
        'clinical_locations/index' => ['title_desc'],
        'clinical_resources/index' => ['oldest', 'title_asc', 'title_desc'],
        'people/provider/index' => ['name-desc'],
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
        if (! \is_string($page) || ! ctype_digit($page)) {
            return null;
        }

        $number = (int) $page;
        if ($number < 2) {
            return null;
        }

        if (! $this->listsInPages($context) && ! $this->hasDirectoryPage($context, $number)) {
            return null;
        }

        $url = CanonicalUrl::value($context, 'permalink');

        return \is_string($url) && $url !== '' ? $url.'?page='.$number : null;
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

        if (! $collection instanceof Collection || ! \is_array($archives)) {
            return false;
        }

        $handle = $collection->handle();

        return \is_string($handle) && \array_key_exists($handle, $archives);
    }

    /**
     * Whether the page carries a locations directory block that reaches the requested page (#2600).
     * The block in table form is not paged by the address.
     *
     * @param  array<array-key, mixed>  $context  The page context.
     * @param  int  $page  The requested page, 2 or more.
     */
    private function hasDirectoryPage(array $context, int $page): bool
    {
        $id = CanonicalUrl::value($context, 'id');
        $entry = \is_string($id) ? Entry::find($id) : null;
        $blocks = $entry instanceof EntryModel ? $entry->value('page_builder') : null;

        if (! \is_array($blocks)) {
            return false;
        }

        return \array_any(
            $blocks,
            fn (mixed $block): bool => \is_array($block)
                && $this->isCardDirectory($block)
                && $this->countLocations($block) > ($page - 1) * self::LOCATIONS_PER_PAGE,
        );
    }

    /**
     * Whether a block is a locations directory that renders as cards.
     *
     * @param  array<array-key, mixed>  $block  The stored block.
     */
    private function isCardDirectory(array $block): bool
    {
        return ($block['type'] ?? null) === self::LOCATIONS_BLOCK
            && ($block['enabled'] ?? true) !== false
            && ($block['layout'] ?? null) !== 'table'
            && ! empty($block['block_heading'])
            && ! empty($block['background_color'])
            && (empty($block['more_query'])
                || (! empty($block['more_heading']) && ! empty($block['more_button_text']) && ! empty($block['more_button_url'])));
    }

    /**
     * How many locations a directory block lists, by the block's own choices.
     *
     * @param  array<array-key, mixed>  $block  The stored block.
     */
    private function countLocations(array $block): int
    {
        /** @var EntryQueryBuilder $query */
        $query = Entry::query();
        $query->where('collection', 'clinical_locations');
        $query->where('site', $this->siteHandle());
        $query->whereStatus('published');
        $query->where('editors_only', '!=', true);

        new FadBlockChoices()->apply($query, [
            'fad_collection' => 'clinical_locations',
            'fad_ids' => $block['clinical_locations'] ?? [],
            'fad_types' => $block['location_types'] ?? [],
            'fad_regions' => $block['regions'] ?? [],
            'fad_expertise' => $block['expertise'] ?? [],
        ]);

        /** @var int $count */
        $count = $query->count();

        return $count;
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
            static fn (string $filter): bool => (request()->query($filter) ?? '') !== ''
        );
    }

    /**
     * Whether an archive is sorted differently from its default, so that its page 2 holds other entries.
     *
     * @param  string  $template  The archive template.
     */
    private function isReordered(string $template): bool
    {
        $sort = request()->query('sort');

        return \array_any(self::REORDERING_SORTS[$template] ?? [], static fn (string $value): bool => $value === $sort);
    }

    /**
     * Whether the current site is a department hub, whose hub template lists nothing in pages.
     */
    private function isHub(): bool
    {
        return app()->bound(DepartmentHubOrganizationLookup::class)
            && app(DepartmentHubOrganizationLookup::class)->organization($this->siteHandle()) !== null;
    }

    /**
     * The current site's handle, which the facade leaves untyped. Statamic falls back to the default site.
     */
    private function siteHandle(): string
    {
        /** @var SiteModel $site */
        $site = Site::current();
        /** @var string $handle */
        $handle = $site->handle();

        return $handle;
    }
}
