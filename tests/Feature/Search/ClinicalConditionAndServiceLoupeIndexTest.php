<?php

declare(strict_types=1);

// cspell:ignore Farr Gorn Rigellian Tribble

use App\Search\Loupe\SiteFilteredLoupeIndex;
use Illuminate\Support\Collection as SupportCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Search;
use Statamic\Search\Comb\Index as CombIndex;
use Statamic\Search\Index;
use Statamic\Search\IndexManager;
use Statamic\Search\QueryBuilder;
use Statamic\Search\Result;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

/**
 * The condition and treatment search indexes run on the `loupe` driver, like the
 * rest of the public search content (#2225 follow-up, #2233).
 *
 * Each test saves entries into its own Stache, builds the index from them and
 * searches it by a title word and by an alternate name. The same searches run with
 * the index switched back to `local`, so the results are shown to match across the
 * two drivers rather than only to exist under one.
 *
 * @command  php artisan test --compact tests/Feature/Search/ClinicalConditionAndServiceLoupeIndexTest.php
 */
dataset('clinical search indexes', [
    'conditions' => ['clinical_conditions'],
    'treatments' => ['clinical_services'],
]);

/**
 * Save a published entry in the collection, with alternate names, without indexing it.
 *
 * @param  list<string>  $alternateNames
 */
function clinicalLoupeEntry(string $collection, string $slug, string $title, array $alternateNames): StatamicEntry
{
    $entry = mustBe(StatamicEntry::class, Entry::make(), 'the probe entry');
    $entry->collection($collection);
    $entry->locale('default');
    $entry->id($collection.'-'.$slug);
    $entry->slug($slug);
    $entry->published(true);
    $entry->data([
        'title' => $title,
        'alternate_name' => array_map(
            static fn (string $name): array => ['type' => 'alternate_name', 'text' => $name],
            $alternateNames,
        ),
    ]);
    $entry->saveQuietly();

    return $entry;
}

/**
 * The ids a search of the index returns, sorted.
 *
 * @return list<string>
 */
function clinicalLoupeSearchIds(Index $index, string $query): array
{
    $hits = mustBe(SupportCollection::class, mustBe(QueryBuilder::class, $index->search($query), 'the search')->get(), 'the search hits');

    return array_values($hits
        ->map(static fn (mixed $hit): string => mustBeString(mustBe(StatamicEntry::class, $hit instanceof Result ? $hit->getSearchable() : $hit, 'a hit')->id(), 'a hit id'))
        ->sort()
        ->all());
}

/**
 * Build the index on the given driver and return what a title search and an
 * alternate-name search find.
 *
 * The index manager keeps one instance per index, so its cache is cleared before the
 * driver is switched; the caller asserts the class of the index it got.
 *
 * @return array{class: class-string, title: list<string>, alternate: list<string>}
 */
function clinicalLoupeResults(string $handle, string $driver): array
{
    config(['statamic.search.indexes.'.$handle.'.driver' => $driver]);
    (fn () => $this->drivers = [])->call(app(IndexManager::class));

    $index = mustBe(Index::class, Search::index($handle), 'the '.$handle.' search index');
    $index->update();

    return [
        'class' => $index::class,
        'title' => clinicalLoupeSearchIds($index, 'Tribble'),
        'alternate' => clinicalLoupeSearchIds($index, 'Gorn'),
    ];
}

beforeEach(function (): void {
    foreach (['clinical_conditions', 'clinical_services'] as $handle) {
        $collection = Collection::make($handle);
        $collection->sites(['default']);
        $collection->searchIndex($handle);
        $collection->save();
    }
});

it('runs the index on the loupe driver', function (string $handle): void {
    expect(config('statamic.search.indexes.'.$handle.'.driver'))->toBe('loupe')
        ->and(config('statamic.search.indexes.'.$handle.'.fields'))->toBe(['title', 'alternate_name']);
})->with('clinical search indexes')->coversNothing();

it('finds an entry by a title word and by an alternate name, as the local driver does', function (string $handle): void {
    clinicalLoupeEntry($handle, 'kirk', 'Tribble Infestation', ['Klingon Fever']);
    clinicalLoupeEntry($handle, 'spock', 'Pon Farr', ['Gorn Bite']);
    clinicalLoupeEntry($handle, 'mccoy', 'Rigellian Fever', []);

    $loupe = clinicalLoupeResults($handle, 'loupe');
    $local = clinicalLoupeResults($handle, 'local');

    expect($loupe)->toBe([
        'class' => SiteFilteredLoupeIndex::class,
        'title' => [$handle.'-kirk'],
        'alternate' => [$handle.'-spock'],
    ])->and($local)->toBe(['class' => CombIndex::class] + $loupe);
})->with('clinical search indexes')->coversNothing();
