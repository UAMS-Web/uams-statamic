<?php

declare(strict_types=1);

namespace App\Scopes;

use Illuminate\Support\Collection as IlluminateCollection;
use Statamic\Entries\Collection;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Query\Builder;
use Statamic\Query\Scopes\Scope;

/**
 * Search-index query scope that keeps non-reader-facing collections out of the
 * unified `default` site-search index (config/statamic/search.php).
 *
 * The `default` index indexes `collection:*` (every collection); this scope
 * constrains it to the reader-facing collections, dropping the ones that are
 * infrastructure or building blocks rather than pages a visitor would search for —
 * reusable content blocks, schema.org objects, table data, logo-list items, lookup
 * and recognition lists — plus
 * the content-type collections surfaced through their own directories rather than
 * site search (calculators, points of interest, organizations, post categories).
 *
 * Clinical conditions and services have public pages only while their collection has
 * a route (UAMS-Web/uams-statamic#2995), so they are dropped only while it has none.
 *
 * It also applies the per-entry `searchable` gate (UAMS-Web/uams-statamic-archive#1060/UAMS-Web/uams-statamic-archive#1438) via
 * {@see ExcludeUnsearchableEntries}, so an entry an editor has flagged out of
 * interactive search is dropped from the unified index too — sharing one gate
 * definition with the per-type `clinical_expertise` index.
 *
 * Applied via the index's `query_scope`, so these entries are never indexed (rather
 * than filtered out per query). The provider (Statamic\Search\Searchables\Entries)
 * applies it *before* `whereStatus('published')` when building the index and *after*
 * it on the per-save membership check, so {@see self::apply()} must not assume a
 * clause order; either way the published / scheduled / expired gate is preserved.
 */
final class ExcludeNonSearchableCollections extends Scope
{
    /**
     * Scope handle referenced by the `default` index's `query_scope`.
     *
     * @var string
     */
    protected static $handle = 'exclude_non_searchable_collections';

    /**
     * Collection handles always kept out of the unified site-search index.
     *
     * @var list<string>
     */
    public const array EXCLUDED_COLLECTIONS = [
        'calculators',
        'campus_anchors',
        'clinical_specializations',
        'faq_categories',
        'geographic_locations',
        'knowledge_base_tags',
        'logo_list_items',
        'logos_item_categories',
        'logos_item_labels',
        'lookup_lists',
        'lookup_options',
        'organizations',
        'patient_types',
        'people_groups',
        'points_of_interest',
        'post_categories',
        'post_tags',
        'recognition_lists',
        'redirect_domains',
        'redirect_hosts',
        'reusable_content',
        'schema_objects',
        'subject_matter',
        'tables',
        'tagged_url_requests',
    ];

    /**
     * Collection handles kept out only while the collection has no route, because its
     * entries then have no address for a result to lead to.
     *
     * @var list<string>
     */
    private const array EXCLUDED_WITHOUT_ROUTE = [
        'clinical_conditions',
        'clinical_services',
    ];

    /**
     * Constrain the entry query to the reader-facing collections and drop the
     * per-entry searchable-gated entries.
     *
     * @param  Builder  $query  Entry query builder
     * @param  array<string, mixed>  $values  Unused — a config query scope passes no request values
     */
    public function apply(
        $query,
        $values
    ): void {
        $readerFacing = self::readerFacingCollections();

        // The search provider (Statamic\Search\Searchables\Entries) applies this
        // query scope in two opposite clause orders:
        //
        //  - `provide()` (full index build) runs it *before* `whereStatus('published')`.
        //    Here a *positive* `whereIn('collection', …)` is required: on the wildcard
        //    `default` index the builder's `$collections` starts empty, and a bare
        //    `whereNotIn('collection', …)` leaves it empty, so `whereStatus()`'s
        //    collection auto-detection reads the per-entry gate's later
        //    `whereNotIn('id', …)` (see ExcludeUnsearchableEntries) as an id filter and
        //    collapses the whole index to that id's single collection. A positive
        //    `whereIn` populates `$collections`, short-circuiting that auto-detection.
        //
        //  - `contains()` (the per-save membership check) runs it *after*
        //    `whereStatus('published')`. There the same positive clause trips the
        //    Stache's "collection clause must come before the status clause" guard
        //    (EntryQueryBuilder::verifyCollectionBeforeStatus). A *negative*
        //    `whereNotIn('collection', …)` — with no such guard — filters the
        //    single-entry check identically once the status collections are resolved.
        //
        // `queriedByStatus` is private with no accessor, so the guard's exception is
        // the only signal Statamic exposes; branch on it rather than duplicate the
        // scope across both provider call sites.
        try {
            $query->whereIn(
                'collection',
                $readerFacing
            );
        } catch (\LogicException) {
            $query->whereNotIn(
                'collection',
                self::excludedCollections()
            );
        }

        // Also drop individual entries an editor has flagged out of interactive
        // search (UAMS-Web/uams-statamic-archive#1060/UAMS-Web/uams-statamic-archive#1438), sharing one gate definition with the per-type
        // `clinical_expertise` index's `exclude_unsearchable_entries` scope.
        ExcludeUnsearchableEntries::excludeUnsearchable($query);
    }

    /**
     * The collection handles kept out of the index now: the ones always kept out, and
     * each of {@see self::EXCLUDED_WITHOUT_ROUTE} that has no route on any site.
     *
     * @return list<string>
     */
    private static function excludedCollections(): array
    {
        $excluded = self::EXCLUDED_COLLECTIONS;
        foreach (self::EXCLUDED_WITHOUT_ROUTE as $handle) {
            $collection = CollectionFacade::findByHandle($handle);

            if (! $collection instanceof Collection || ! self::hasRoute($collection)) {
                $excluded[] = $handle;
            }
        }

        return $excluded;
    }

    /**
     * Whether a collection has a route on at least one of its sites.
     */
    private static function hasRoute(Collection $collection): bool
    {
        /** @var IlluminateCollection<string, string|null> $routes */
        $routes = $collection->routes();

        return $routes->filter()->isNotEmpty();
    }

    /**
     * The reader-facing collection handles indexed by the unified `default` search
     * index: every collection minus {@see self::excludedCollections()}. Derived from
     * the deny-list so that list stays the single source of truth.
     *
     * @return list<string>
     */
    private static function readerFacingCollections(): array
    {
        $excluded = self::excludedCollections();
        $handles = [];
        foreach (CollectionFacade::handles() as $handle) {
            // Equivalent: the handle is checked to be a string and every listed
            // collection is a non-numeric string, so a loose in_array() matches as
            // the strict one does.
            // @pest-mutate-ignore: TrueToFalse
            if (\is_string($handle) && ! \in_array($handle, $excluded, true)) {
                $handles[] = $handle;
            }
        }

        return $handles;
    }
}
