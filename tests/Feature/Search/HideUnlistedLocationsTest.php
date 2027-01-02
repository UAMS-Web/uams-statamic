<?php

declare(strict_types=1);

use App\Scopes\HideUnlistedLocations;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Scope;
use Statamic\Query\ItemQueryBuilder;
use Statamic\Search\Result;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

covers(HideUnlistedLocations::class);

/**
 * The `/search` results page leaves out a location excluded from the primary location list.
 *
 * @command  php artisan test --compact tests/Feature/Search/HideUnlistedLocationsTest.php
 */
beforeEach(function (): void {
    foreach (['clinical_locations', 'people'] as $handle) {
        $collection = Collection::make($handle);
        $collection->routes('/'.$handle.'/{slug}');
        $collection->save();
    }
});

/**
 * Save a published entry and return it as a search hit.
 *
 * @param  array<string, mixed>  $data
 */
function unlistedLocationHit(string $collection, string $slug, array $data = []): Result
{
    $entry = mustBe(StatamicEntry::class, Entry::make(), 'an entry');
    $entry->collection($collection);
    $entry->id($slug);
    $entry->slug($slug);
    $entry->published(true);
    $entry->data(['title' => ucfirst($slug), ...$data]);
    $entry->saveQuietly();

    return new Result($entry, 'entry');
}

/**
 * The ids the scope leaves in a query over these hits.
 *
 * @param  list<Result>  $hits
 * @return list<mixed>
 */
function idsAfterUnlistedScope(array $hits): array
{
    $query = new ItemQueryBuilder;
    $query->withItems(collect($hits));
    (new HideUnlistedLocations)->apply($query, []);

    return array_values(array_map(
        static fn (mixed $hit): mixed => mustBe(StatamicEntry::class, mustBe(Result::class, $hit, 'a hit')->getSearchable(), 'an entry')->id(),
        mustBe(Illuminate\Support\Collection::class, $query->get(), 'results')->all()
    ));
}

it('is one of the scopes every results listing applies', function (): void {
    // aether-clinical adds a scope of its own to the list
    expect(explode('|', mustBeString(config('aether-search.always_scope'), 'always_scope')))
        ->toContain('hide_private_search_results', 'hide_unlisted_locations')
        ->and(Scope::find('hide_unlisted_locations'))->toBeInstanceOf(HideUnlistedLocations::class);
});

it('drops a location excluded from the primary list, and nothing else', function (): void {
    expect(idsAfterUnlistedScope([
        unlistedLocationHit('clinical_locations', 'sickbay'),
        unlistedLocationHit('clinical_locations', 'brig', ['hidden_query' => true]),
        unlistedLocationHit('clinical_locations', 'bridge', ['hidden_query' => false]),
        unlistedLocationHit('people', 'spock', ['hidden_query' => true]),
    ]))->toBe(['sickbay', 'bridge', 'spock']);
});

it('leaves the results alone when every location is listed', function (): void {
    expect(idsAfterUnlistedScope([unlistedLocationHit('clinical_locations', 'sickbay')]))->toBe(['sickbay']);
});

it('leaves the locations index whole, which the Control Panel searches', function (): void {
    expect(config('statamic.search.indexes.clinical_locations'))->not->toHaveKey('query_scope');
});

it('does nothing to a value that is not a query', function (): void {
    // With no location to leave out, the scope would stop before it reaches the value
    unlistedLocationHit('clinical_locations', 'brig', ['hidden_query' => true]);

    (new HideUnlistedLocations)->apply('sickbay', []);
})->throwsNoExceptions();
