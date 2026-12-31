<?php

declare(strict_types=1);

use App\Stache\CollectionEntriesStore;
use App\Stache\KeepIndexNames;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;
use Statamic\Facades\Taxonomy;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Stache\Stores\AggregateStore;
use Statamic\Taxonomies\Taxonomy as TaxonomyItem;
use Tests\Support\StacheIsolatedTestCase;

/**
 * The names of the Stache indexes in use outlive `cache:clear`, and the indexes do not (#2766).
 *
 * The tests send the two events that the command sends, around a flush of the Stache's own store. The command itself
 * would also delete the cached facades that every test process in the checkout shares.
 *
 * @command php artisan test --compact tests/Feature/Stache/KeepIndexNamesTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(KeepIndexNames::class);

/**
 * Clear the Stache's cache store as `cache:clear` does.
 *
 * @param  string|null  $named  The store the command is told to clear, or null for the Stache's own
 * @param  Closure(): void|null  $meanwhile  What happens between the clear and the end of the command
 */
function clearStacheCacheStore(?string $named = null, ?Closure $meanwhile = null): void
{
    $store = $named ?? mustBeString(config('statamic.stache.cache_store'), 'the Stache cache store');

    Event::dispatch('cache:clearing', [$store, []]);
    Stache::cacheStore()->flush();

    if ($meanwhile instanceof Closure) {
        $meanwhile();
    }

    Event::dispatch('cache:cleared', [$store, []]);
}

/**
 * What a store's list of names holds.
 */
function storedIndexNames(string $store): mixed
{
    return Stache::cacheStore()->get("stache::indexes::{$store}::_indexes");
}

beforeEach(function (): void {
    $officers = Collection::make('officers');
    $officers->saveQuietly();

    $entry = mustBe(EntryItem::class, Entry::make(), 'the entry');
    $entry->collection('officers');
    $entry->slug('spock');
    $entry->data(['title' => 'Spock', 'rank' => 'commander']);
    $entry->saveQuietly();

    // A filter makes Statamic build the index of `rank` and record its name
    $query = mustBe(EntryQueryBuilder::class, Entry::query(), 'the query');
    $query->where('collection', 'officers');
    $query->where('rank', 'commander');

    expect($query->count())->toBe(1)
        ->and(storedIndexNames('entries::officers'))->toContain('rank');
});

it('keeps the names and clears the indexes', function (): void {
    $names = storedIndexNames('entries::officers');

    clearStacheCacheStore();

    expect(storedIndexNames('entries::officers'))->toBe($names)
        ->and(Stache::cacheStore()->get('stache::indexes::entries::officers::rank'))->toBeNull();
});

it('tells the warm of the next process which indexes to build', function (): void {
    clearStacheCacheStore();

    // A store made now has read nothing before the clear, like the one in a new process
    $entries = mustBe(AggregateStore::class, Stache::store('entries'), 'the entries store');
    $fresh = app(CollectionEntriesStore::class);
    $fresh->setChildKey('officers');
    $fresh->setParent($entries);

    expect($fresh->indexes())->toHaveKey('rank');
});

it('keeps the names of a store that has no stores inside it, and of a taxonomy', function (): void {
    mustBe(TaxonomyItem::class, Taxonomy::make('ships'), 'the taxonomy')->save();
    Stache::cacheStore()->forever('stache::indexes::collections::_indexes', ['path', 'title']);
    Stache::cacheStore()->forever('stache::indexes::terms::ships::_indexes', ['registry']);

    clearStacheCacheStore();

    expect(storedIndexNames('collections'))->toBe(['path', 'title'])
        ->and(storedIndexNames('terms::ships'))->toBe(['registry']);
});

it('adds the names a visit recorded while the cache was being cleared', function (): void {
    Stache::cacheStore()->forever('stache::indexes::entries::officers::_indexes', [3 => 'rank', 5 => 'title']);

    clearStacheCacheStore(meanwhile: function (): void {
        Stache::cacheStore()->forever('stache::indexes::entries::officers::_indexes', ['title', 'ship']);
    });

    expect(storedIndexNames('entries::officers'))->toBe(['rank', 'title', 'ship']);
});

it('writes no list for a store that had none', function (): void {
    Stache::cacheStore()->forget('stache::indexes::entries::officers::_indexes');

    clearStacheCacheStore();

    expect(storedIndexNames('entries::officers'))->toBeNull();
});

it('does nothing when another cache store is cleared', function (): void {
    clearStacheCacheStore('kept');

    expect(storedIndexNames('entries::officers'))->toBeNull();
});

it('forgets the names once they are back', function (): void {
    clearStacheCacheStore();
    Stache::cacheStore()->flush();

    Event::dispatch('cache:cleared', ['kept', []]);

    expect(storedIndexNames('entries::officers'))->toBeNull();
});

it('forgets the names of a clear that failed', function (): void {
    // A clear that fails sends no second event
    Event::dispatch('cache:clearing', [config('statamic.stache.cache_store'), []]);
    clearStacheCacheStore('kept');

    expect(storedIndexNames('entries::officers'))->toBeNull();
});

it('knows the default store by no name and by its own', function (?string $named, ?string $stache, bool $kept): void {
    // Both names lead to stores in memory, so that no test reads or writes the shared cache
    config([
        'cache.default' => 'first',
        'cache.stores.first' => ['driver' => 'array', 'serialize' => true],
        'statamic.stache.cache_store' => $stache,
    ]);
    Stache::cacheStore()->forever('stache::indexes::collections::_indexes', ['title']);

    $names = app(KeepIndexNames::class);
    $names->remember($named);
    Cache::store('first')->flush();
    $names->restore();

    expect(Cache::store('first')->get('stache::indexes::collections::_indexes'))->toBe($kept ? ['title'] : null);
})->with([
    'no name, the Stache on the default store' => [null, null, true],
    'its own name, the Stache on the default store' => ['first', null, true],
    'no name, the Stache naming the default store' => [null, 'first', true],
    'another store' => ['kept', null, false],
]);
