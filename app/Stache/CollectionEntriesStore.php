<?php

declare(strict_types=1);

namespace App\Stache;

use Statamic\Entries\Collection;
use Statamic\Entries\Entry as BaseEntry;
use Statamic\Facades\Blink;
use Statamic\Stache\Stores\CollectionEntriesStore as BaseStore;
use UAMSWeb\Aether\Shared\Entries\EntryClassRegistry;

/**
 * Stache child store that hydrates the entries of a collection that registers its own
 * entry class as that class on every read path.
 *
 * `App\Entries\EntryRepository` already re-instantiates the correct class for
 * `Entry::find()`, but the Stache index and query builder build entries
 * straight from the store via `makeItemFromFile()`, which always returns the
 * stock `Statamic\Entries\Entry`. That matters because the `uri` index is
 * derived by calling `uri()` on the stored entry (`ResolveValue`), and
 * `Data::findByUri()` reads that index. Without this store, a registered class's
 * routing (the knowledge base add-on's `KnowledgeBaseEntry::routeData()` mount
 * token, `PersonEntry`'s profile-page suppression) would only apply to entries
 * fetched through `find()` and would be invisible to the index, the query
 * builder, breadcrumbs, and routing.
 *
 * Rather than copy core's `makeItemFromFile()` (which leans on private helpers
 * such as `getDateFromPath()`), we let the parent build the entry normally and
 * then re-wrap the row into the registered class, mirroring the approach in
 * `App\Entries\EntryRepository::reinstantiateEntryFromParentRow()`.
 */
class CollectionEntriesStore extends BaseStore
{
    /** @return array<array-key, string> */
    #[\Override]
    protected function storeIndexes(): array
    {
        /** @var array<array-key, string> $indexes */
        $indexes = parent::storeIndexes();

        if ($this->childKey() !== 'people') {
            return $indexes;
        }

        // The first definition wins when Statamic combines indexes, including its default title index.
        return [
            'redirect' => PeopleListingIndex::class,
            'people_groups' => PeopleListingIndex::class,
            'sort_text_alpha' => PeopleListingIndex::class,
            'title' => PeopleListingIndex::class,
        ] + $indexes;
    }

    /**
     * Build an entry from a content file, re-wrapping a registered collection's rows.
     *
     * @param  string  $path  Absolute path to the entry's content file
     * @param  string  $contents  Raw file contents
     * @return BaseEntry The hydrated entry (`KnowledgeBaseEntry` for `knowledge_bases`, `PersonEntry` for `people`)
     */
    #[\Override]
    public function makeItemFromFile($path, $contents): BaseEntry
    {
        // Let core build the entry normally (correct slug, date, blink, disk writes).
        /** @var BaseEntry $entry */
        $entry = parent::makeItemFromFile($path, $contents);

        // ---
        // A collection that registers its own entry class on aether-shared's
        // EntryClassRegistry (#1653): re-wrap the row as that class. For `people`
        // that is PersonEntry, so profile-page suppression (`route()` → null when
        // `visibility_level` is below Full) reaches the `uri` index, the query builder, and
        // routing, not just `Entry::find()`. For `knowledge_bases` it is the knowledge base
        // add-on's KnowledgeBaseEntry (#1619), whose `mount_prefix` route token does the same.
        // The EntryContract binding only covers `find()`; the index path builds straight
        // from this store.
        // ---
        $handle = $entry->collectionHandle();
        $class = app(EntryClassRegistry::class)->classFor(\is_string($handle) ? $handle : null);

        // A collection with no registered class keeps the stock entry
        if ($class === null) {
            // Return the stock entry unchanged
            return $entry;
        }

        // Re-wrap the stock row into the registered class, copying its state.
        $registeredEntry = new $class;
        $registeredEntry->id($entry->id());
        $registeredEntry->collection($entry->collectionHandle());
        $registeredEntry->locale($entry->locale());
        $registeredEntry->published($entry->published());
        $registeredEntry->data($entry->data());
        $registeredEntry->slug($entry->slug());
        $registeredEntry->initialPath($entry->initialPath());

        // Preserve the publish instant only when the collection is dated,
        // so path() stays aligned with the stored file.
        $registeredCollection = $entry->collection();
        // The parent built the entry from this store's own collection, so the check
        // only narrows the type; it is never false.
        // @pest-mutate-ignore: InstanceOfToTrue
        if ($registeredCollection instanceof Collection && $registeredCollection->dated()) {
            // Copy the date across to the re-wrapped instance
            $registeredEntry->date($entry->date());
        }

        // Preserve the origin relationship for localizations.
        if ($entry->hasOrigin()) {
            // Copy the origin id across to the re-wrapped instance
            $registeredEntry->origin($entry->origin());
        }

        // Preserve the explicit blueprint so the class's behavior resolves.
        if ($blueprint = $entry->get('blueprint')) {
            // Copy the blueprint handle across to the re-wrapped instance
            $registeredEntry->blueprint($blueprint);
        }

        // ---
        // Core blinks the stock entry under `structure-entries` so URI building can
        // find it before it is persisted. Overwrite that with the re-wrapped entry so
        // every consumer sees the registered class. A structured collection
        // (`knowledge_bases`) builds its URIs from it; for a flat one the overwrite
        // only keeps the blinked copy the same class as the stored one.
        // ---
        /** @var \Spatie\Blink\Blink $structureEntries */
        $structureEntries = Blink::store('structure-entries');
        $rawId = $registeredEntry->id();
        // An id read from a content file is a string or an integer, and Blink keys an
        // integer and its digit string alike, so neither the cast nor the fallback for a
        // non-scalar id can change what is stored.
        // @pest-mutate-ignore: RemoveStringCast, EmptyStringToNotEmpty
        $entryId = is_scalar($rawId) ? (string) $rawId : '';
        $structureEntries->put($entryId, $registeredEntry);

        // Return the re-wrapped entry
        return $registeredEntry;
    }
}
