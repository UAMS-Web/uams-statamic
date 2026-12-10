<?php

declare(strict_types=1);

use App\Search\Loupe\SiteFilteredLoupeIndex;
use Illuminate\Support\Collection as SupportCollection;
use Statamic\Contracts\Search\Result;
use Statamic\Contracts\Search\Searchable;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Search;
use Statamic\Facades\Site;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

covers(SiteFilteredLoupeIndex::class);

/**
 * The parameters `SiteFilteredLoupeIndex::lookupInSites()` hands Loupe, read from the hits a real
 * Loupe index returns (#1864).
 *
 * Each test saves `people` entries into its own Stache and builds a `loupe` index over their
 * `title` and `content`, so the settings this class reads (ranking score threshold, highlight
 * and snippet attributes, highlight tags, snippet length) are checked by their effect on the
 * hits, with nothing stubbed. `LoupeSiteSearchTest` covers the site filter itself.
 *
 * @command  php artisan test --compact tests/Feature/Search/SiteFilteredLoupeIndexTest.php
 */

/**
 * Save a published `people` entry on the default site, without touching any search index.
 */
function siteFilteredLoupePerson(string $slug, string $title, string $content = ''): StatamicEntry
{
    /** @var StatamicEntry $entry */
    $entry = Entry::make();
    $entry->collection('people');
    $entry->locale('default');
    $entry->slug($slug);
    $entry->published(true);
    $entry->data(['title' => $title, 'content' => $content]);
    $entry->saveQuietly();

    return $entry;
}

/**
 * A `loupe` index over the `people` entries' title and content, with the given settings.
 *
 * @param  string  $handle  The index handle, unique within a test.
 * @param  array<string, mixed>  $settings  Settings merged over the index's own.
 * @param  bool  $build  Whether to build the index from the saved entries.
 */
function siteFilteredLoupeProbeIndex(string $handle, array $settings = [], bool $build = true): SiteFilteredLoupeIndex
{
    config()->set('statamic.search.indexes.'.$handle, [
        'driver' => 'loupe',
        'searchables' => 'collection:people',
        'fields' => ['title', 'content'],
        ...$settings,
    ]);

    $index = mustBe(SiteFilteredLoupeIndex::class, Search::index($handle), 'the '.$handle.' search index');

    if ($build) {
        $index->update();
    }

    return $index;
}

/**
 * The `_rankingScore` of a hit, which must be a float.
 *
 * @param  mixed  $hit  One hit of a lookup.
 */
function siteFilteredLoupeRankingScore(mixed $hit): float
{
    $score = is_array($hit) ? ($hit['_rankingScore'] ?? null) : null;

    if (! is_float($score)) {
        throw new UnexpectedValueException('A hit has no float _rankingScore.');
    }

    return $score;
}

/**
 * One formatted attribute of a hit.
 *
 * @param  SupportCollection<int, array<string, mixed>>  $hits  The hits of a lookup.
 * @param  string  $attribute  The attribute to read from the first hit's `_formatted`.
 */
function siteFilteredLoupeFormatted(SupportCollection $hits, string $attribute): string
{
    $first = $hits->first();
    $formatted = is_array($first) ? ($first['_formatted'] ?? null) : null;

    return is_array($formatted) ? mustBeString($formatted[$attribute] ?? null, 'the formatted '.$attribute) : '';
}

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Starfleet Academy', 'url' => '/', 'locale' => 'en_US'],
        'second' => ['name' => 'Deep Space Nine', 'url' => '/second/', 'locale' => 'en_US'],
    ]);

    $collection = Collection::make('people');
    $collection->routes('/people/{slug}');
    $collection->sites(['default', 'second']);
    $collection->save();
});

it('builds its configuration once and hands back the same one after', function (): void {
    $index = siteFilteredLoupeProbeIndex('probe', build: false);

    expect($index->configuration())->toBe($index->configuration())
        ->and($index->configuration()->getFilterableAttributes())->toContain(SiteFilteredLoupeIndex::SITE_ATTRIBUTE);
});

it('stores no site for a searchable that reports no queryable values', function (): void {
    $searchable = new class implements Searchable
    {
        public function getSearchValue(string $field): string
        {
            return $field === 'title' ? 'James T. Kirk' : 'Captain of the Enterprise';
        }

        public function getSearchReference(): string
        {
            return 'probe::kirk';
        }

        public function toSearchResult(): Result
        {
            throw new LogicException('Not searched in this test.');
        }
    };

    expect(siteFilteredLoupeProbeIndex('probe', build: false)->fields($searchable))
        ->toBe(['title' => 'James T. Kirk', 'content' => 'Captain of the Enterprise']);
});

it('finds nothing for an empty list of sites', function (): void {
    siteFilteredLoupePerson('kirk', 'James T. Kirk');

    $index = siteFilteredLoupeProbeIndex('probe');

    // The same query on every site finds the entry, so the empty result is the site list's doing
    expect($index->lookupInSites('kirk', null))->toHaveCount(1)
        ->and($index->lookupInSites('kirk', []))->toHaveCount(0);
});

it('scores each hit as its ranking score times 100, rounded down, and keeps its fields', function (): void {
    $titles = [
        'kirk' => 'Kirk',
        'james-kirk' => 'James Kirk',
        'james-t-kirk' => 'James Tiberius Kirk',
        'captain-kirk' => 'Captain James Tiberius Kirk of the Starship Enterprise',
        'spock' => 'Spock',
    ];

    $references = [];

    // Spock matches in `content`, the second attribute, so Loupe ranks that hit below 1.0
    foreach ($titles as $slug => $title) {
        $references[$title] = siteFilteredLoupePerson($slug, $title, $slug === 'spock' ? 'First officer, serving under Kirk' : '')->getSearchReference();
    }

    $hits = siteFilteredLoupeProbeIndex('probe')->lookupInSites('kirk', null);

    expect($hits)->toHaveCount(5);

    $fractions = [];

    foreach ($hits as $hit) {
        $score = siteFilteredLoupeRankingScore($hit);
        $title = mustBeString($hit['title'] ?? null, 'a hit title');

        expect($hit['search_score'] ?? null)->toBe(floor($score * 100))
            ->and($hit['reference'] ?? null)->toBe($references[$title])
            ->and($score)->toBeGreaterThan(0.0);

        $fractions[] = $score * 100 - floor($score * 100);
    }

    // Rounding up, or to the nearest, gives a different score only for a hit whose score times
    // 100 has a fraction of a half or more, so at least one hit here must have one
    expect(array_filter($fractions, fn (float $fraction): bool => $fraction >= 0.5))->not->toBeEmpty();
});

it('keeps only the hits whose ranking score reaches the threshold, given as a numeric string', function (): void {
    siteFilteredLoupePerson('kirk', 'Kirk');
    siteFilteredLoupePerson('james-t-kirk', 'James Tiberius Kirk');
    siteFilteredLoupePerson('captain-kirk', 'Captain James Tiberius Kirk of the Starship Enterprise');

    // A match in `content`, the second attribute, ranks below a match in `title`
    siteFilteredLoupePerson('spock', 'Spock', 'First officer, serving under Kirk');

    $scores = siteFilteredLoupeProbeIndex('probe')->lookupInSites('kirk', null)
        ->map(fn (array $hit): float => siteFilteredLoupeRankingScore($hit))
        ->all();

    if ($scores === []) {
        throw new UnexpectedValueException('The search found none of the entries.');
    }

    $top = max($scores);

    // The threshold must fall between the scores, or it keeps every hit or none
    expect(count($scores))->toBe(4)
        ->and(min($scores))->toBeLessThan($top);

    $kept = siteFilteredLoupeProbeIndex('strict', ['ranking_score_threshold' => (string) $top])->lookupInSites('kirk', null);

    expect($kept->count())->toBe(count(array_filter($scores, fn (float $score): bool => $score >= $top)))
        ->and($kept->count())->toBeLessThan(count($scores));
});

it('highlights the highlight and snippet attributes with the configured tags', function (array $tags): void {
    siteFilteredLoupePerson('kirk', 'James Kirk', 'Captain Kirk commands the Enterprise');

    $hits = siteFilteredLoupeProbeIndex('probe', [
        'highlight_attributes' => ['title'],
        'snippet_attributes' => ['content' => 10],
        'highlight_tags' => $tags,
    ])->lookupInSites('kirk', null);

    expect($hits)->toHaveCount(1)
        ->and(siteFilteredLoupeFormatted($hits, 'title'))->toBe('James <b>Kirk</b>')
        ->and(siteFilteredLoupeFormatted($hits, 'content'))->toContain('<b>Kirk</b>');
})->with([
    'tags as a list' => [['<b>', '</b>']],
    'tags with keys' => [['open' => '<b>', 'close' => '</b>']],
]);

it('takes whole-number snippet settings given as floats', function (): void {
    siteFilteredLoupePerson('kirk', 'James Kirk', 'Captain Kirk commands the Enterprise');

    $hits = siteFilteredLoupeProbeIndex('probe', [
        'snippet_attributes' => ['content'],
        'snippet_length' => 10.0,
        'snippet_max_fragments' => 2.0,
    ])->lookupInSites('kirk', null);

    expect($hits)->toHaveCount(1)
        ->and(siteFilteredLoupeFormatted($hits, 'content'))->toContain('Kirk');
});

it('refuses a highlight attributes setting that is not a list of strings, naming the index', function (mixed $setting): void {
    $index = siteFilteredLoupeProbeIndex('probe', ['highlight_attributes' => $setting], build: false);

    expect(fn () => $index->lookupInSites('kirk', null))
        ->toThrow(UnexpectedValueException::class, 'Search index [probe] setting [highlight_attributes] must hold a list of strings.');
})->with([
    'a string' => ['title'],
    'a list holding a number' => [['title', 7]],
]);
