<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Term;
use Statamic\Fields\Blueprint;
use Statamic\Globals\GlobalSet as GlobalSetItem;
use Statamic\Globals\Variables;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Taxonomies\LocalizedTerm;

/**
 * Choose the entries, global-set localizations and terms a scan reads (UAMS-Web/uams-statamic#2376).
 *
 * The first of the three parts `LinkExtractor` was split into: it loads each content item,
 * builds the `OccurrenceContext` that says where its links were found, and hands its stored data
 * to `FieldTreeWalker`. The surviving mutants its `@pest-mutate-ignore` comments name are argued
 * in `LinkExtractor`'s docblock.
 */
final class LinkSourceWalker
{
    /**
     * @param  FieldTreeWalker  $fields  Walks each item's stored data against its blueprint.
     */
    public function __construct(private readonly FieldTreeWalker $fields) {}

    /**
     * Walk the entries a scan is scoped to, or every entry when no scope is given.
     *
     * Scoping happens in the query, so an entry outside the scope is never loaded.
     *
     * @param  string|null  $site  Site handle to scope to, or null for every site.
     * @param  string|null  $collection  Collection handle to scope to, or null for every one.
     * @param  string|null  $entryId  Entry id to scope to, or null for every entry.
     * @return int How many entries were loaded.
     */
    public function walkEntries(?string $site = null, ?string $collection = null, ?string $entryId = null): int
    {
        if ($site === null && $collection === null && $entryId === null) {
            /** @var Collection<int, EntryItem> $all */
            $all = Entry::all();
        } else {
            /** @var EntryQueryBuilder $query */
            $query = Entry::query();

            if ($collection !== null) {
                /** @var EntryQueryBuilder $query */
                $query = $query->where('collection', $collection);
            }

            if ($site !== null) {
                /** @var EntryQueryBuilder $query */
                $query = $query->where('site', $site);
            }

            if ($entryId !== null) {
                /** @var EntryQueryBuilder $query */
                $query = $query->where('id', $entryId);
            }

            /** @var Collection<int, EntryItem> $all */
            $all = $query->get();
        }

        $loaded = 0;

        foreach ($all as $entry) {
            $loaded++;

            $id = $entry->id();
            $blueprint = $entry->blueprint();
            // Class 1 in `LinkExtractor`'s docblock: the value is always the narrowed type, so the guard never fires.
            // @pest-mutate-ignore: ContinueToBreak
            if (! \is_string($id)) {
                continue;
            }

            // Class 1 in `LinkExtractor`'s docblock: a narrowing guard larastan requires at level 10. The
            // facade cannot hand back the wrong type, so no fixture reaches the false branch.
            // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
            if (! $blueprint instanceof Blueprint) {
                continue;
            }

            $collection = $entry->collectionHandle();
            $locale = $entry->locale();

            $this->fields->walkFieldMap(
                $this->dataArray($entry),
                BlueprintFieldMap::fromFields($blueprint->fields()),
                new OccurrenceContext(
                    ContentItemType::Entry,
                    // Class 2 in `LinkExtractor`'s docblock: the fallback arm is unreachable -- this value is always
                    // a string -- so no input can observe what the `''` is replaced with.
                    // @pest-mutate-ignore: EmptyStringToNotEmpty
                    \is_string($collection) ? $collection : '',
                    $id,
                    // Class 2 in `LinkExtractor`'s docblock: the fallback arm is unreachable -- this value is always
                    // a string -- so no input can observe what the `''` is replaced with.
                    // @pest-mutate-ignore: EmptyStringToNotEmpty
                    \is_string($locale) ? $locale : '',
                ),
                [],
            );
        }

        return $loaded;
    }

    /**
     * Walk every localization of every global set.
     */
    public function walkGlobals(): void
    {
        foreach (GlobalSet::all() as $set) {
            // Class 1 in `LinkExtractor`'s docblock: a narrowing guard larastan requires at level 10. The
            // facade cannot hand back the wrong type, so no fixture reaches the false branch.
            // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
            if (! $set instanceof GlobalSetItem) {
                continue;
            }

            $blueprint = $set->blueprint();
            $handle = $set->handle();
            // Class 1 in `LinkExtractor`'s docblock: a narrowing guard larastan requires at level 10. The
            // facade cannot hand back the wrong type, so no fixture reaches the false branch.
            // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
            if (! $blueprint instanceof Blueprint) {
                continue;
            }

            // Class 1 in `LinkExtractor`'s docblock: the value is always the narrowed type, so the guard never fires.
            // @pest-mutate-ignore: ContinueToBreak
            if (! \is_string($handle)) {
                continue;
            }

            $fields = BlueprintFieldMap::fromFields($blueprint->fields());
            $localizations = $set->localizations();

            // Class 1 in `LinkExtractor`'s docblock: the value is always the narrowed type, so the guard never fires.
            // @pest-mutate-ignore: ContinueToBreak
            if (! is_iterable($localizations)) {
                continue;
            }

            foreach ($localizations as $locale => $localization) {
                // Class 1 in `LinkExtractor`'s docblock: a narrowing guard larastan requires at level 10. The
                // facade cannot hand back the wrong type, so no fixture reaches the false branch.
                // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
                if (! $localization instanceof Variables) {
                    continue;
                }

                $this->fields->walkFieldMap(
                    $this->dataArray($localization),
                    $fields,
                    new OccurrenceContext(
                        ContentItemType::Global,
                        $handle,
                        $handle,
                        // Class 2 in `LinkExtractor`'s docblock: the fallback arm is unreachable -- this value is always
                        // a string -- so no input can observe what the `''` is replaced with.
                        // @pest-mutate-ignore: EmptyStringToNotEmpty
                        \is_string($locale) ? $locale : '',
                    ),
                    [],
                );
            }
        }
    }

    /**
     * Walk every term in every taxonomy.
     */
    public function walkTerms(): void
    {
        /** @var Collection<int, mixed> $all */
        $all = Term::all();

        foreach ($all as $term) {
            // Class 1 in `LinkExtractor`'s docblock: a narrowing guard larastan requires at level 10. The
            // facade cannot hand back the wrong type, so no fixture reaches the false branch.
            // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
            if (! $term instanceof LocalizedTerm) {
                continue;
            }

            $blueprint = $term->blueprint();
            $id = $term->id();
            // Class 1 in `LinkExtractor`'s docblock: a narrowing guard larastan requires at level 10. The
            // facade cannot hand back the wrong type, so no fixture reaches the false branch.
            // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
            if (! $blueprint instanceof Blueprint) {
                continue;
            }

            // Class 1 in `LinkExtractor`'s docblock: the value is always the narrowed type, so the guard never fires.
            // @pest-mutate-ignore: ContinueToBreak
            if (! \is_string($id)) {
                continue;
            }

            $taxonomy = $term->taxonomyHandle();
            $locale = $term->locale();

            $this->fields->walkFieldMap(
                $this->dataArray($term),
                BlueprintFieldMap::fromFields($blueprint->fields()),
                new OccurrenceContext(
                    ContentItemType::Term,
                    // Class 2 in `LinkExtractor`'s docblock: the fallback arm is unreachable -- this value is always
                    // a string -- so no input can observe what the `''` is replaced with.
                    // @pest-mutate-ignore: EmptyStringToNotEmpty
                    \is_string($taxonomy) ? $taxonomy : '',
                    $id,
                    // Class 2 in `LinkExtractor`'s docblock: the fallback arm is unreachable -- this value is always
                    // a string -- so no input can observe what the `''` is replaced with.
                    // @pest-mutate-ignore: EmptyStringToNotEmpty
                    \is_string($locale) ? $locale : '',
                ),
                [],
            );
        }
    }

    /**
     * Read an item's stored data as an array (the `data()` getter is untyped).
     *
     * @param  EntryItem|Variables|LocalizedTerm  $item  The content item.
     * @return array<string, mixed> Its stored values, keyed by field handle.
     */
    private function dataArray(EntryItem|Variables|LocalizedTerm $item): array
    {
        /** @var Collection<string, mixed> $data */
        $data = $item->data();

        return $data->all();
    }
}
