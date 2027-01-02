<?php

declare(strict_types=1);

namespace App\Scopes;

use App\Search\PrivateEntryVisibility;
use Statamic\Entries\Entry;
use Statamic\Entries\EntryCollection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Query\Builder;
use Statamic\Query\Scopes\Scope;
use Statamic\Stache\Query\EntryQueryBuilder;

/**
 * Keeps the locations an editor excluded from the primary location list (`hidden_query`)
 * out of the `/search` results page, as the WordPress site does.
 *
 * It filters the results of a search, like {@see HidePrivateSearchResults}, and not the
 * `clinical_locations` index: the Control Panel searches its list of locations through that
 * index, and editors have to keep finding these. The type-ahead applies the same rule
 * through {@see PrivateEntryVisibility}, so the two surfaces cannot disagree.
 */
final class HideUnlistedLocations extends Scope
{
    /**
     * Scope handle the `/search` results listing passes as part of its `query_scope`.
     *
     * @var string
     */
    protected static $handle = 'hide_unlisted_locations';

    /**
     * The collection that carries the switch.
     */
    private const string COLLECTION = 'clinical_locations';

    /**
     * The switch "Exclude this location from the primary location list?".
     */
    private const string SWITCH = 'hidden_query';

    /**
     * Drop the hits that are an unlisted location.
     *
     * @param  mixed  $query  The search query builder
     * @param  mixed  $values  The tag parameters (unused)
     */
    public function apply(
        mixed $query,
        mixed $values
    ): void {
        // Stop when the scope is not applied to a Statamic query builder
        if (! $query instanceof Builder) {
            return;
        }

        /** @var EntryQueryBuilder $lookup */
        $lookup = EntryFacade::query();
        $lookup->where('collection', self::COLLECTION);
        $lookup->where(self::SWITCH, true);

        /** @var EntryCollection<int, Entry> $unlisted */
        $unlisted = $lookup->get();

        // Leave the query untouched when every location is listed
        if ($unlisted->isEmpty()) {
            return;
        }

        $ids = [];
        foreach ($unlisted as $location) {
            $ids[] = $location->id();
        }

        $query->whereNotIn('id', $ids);
    }

    /**
     * Whether the entry is a location excluded from the primary location list.
     */
    public static function isUnlisted(Entry $entry): bool
    {
        // `value()` resolves the switch a localization inherits
        return $entry->collectionHandle() === self::COLLECTION && $entry->value(self::SWITCH) === true;
    }
}
