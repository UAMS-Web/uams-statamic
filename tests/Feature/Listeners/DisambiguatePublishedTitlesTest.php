<?php

declare(strict_types=1);

use App\Listeners\DisambiguateEntryTitle;
use App\Services\TitleDisambiguator;
use Illuminate\Support\Collection;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

covers(DisambiguateEntryTitle::class, TitleDisambiguator::class);

/**
 * Which entries are numbered when real entries are saved and published (#2806): only a published
 * entry, and only when another published entry in its collection and site has the title.
 *
 * Every case runs in two sites, and in a collection whose titles editors type as well as one
 * whose `title_format` holds the `{{ disambiguate_title }}` tag.
 *
 * @command  php artisan test --compact tests/Feature/Listeners/DisambiguatePublishedTitlesTest.php
 */

/** The collection the entries are saved in. */
const PUBLISHED_TITLES_COLLECTION = 'published_titles_test';

/**
 * Create the collection and return the handle of the site to save in.
 *
 * @param  int  $siteIndex  Which configured site to use.
 * @param  string|null  $titleFormat  The collection's title format, or null for typed titles.
 */
function publishedTitlesSite(int $siteIndex, ?string $titleFormat): string
{
    /** @var Collection<string, Statamic\Sites\Site> $sites */
    $sites = Site::all();
    /** @var list<string> $handles */
    $handles = $sites->map(fn (Statamic\Sites\Site $site): mixed => $site->handle())->values()->all();

    $collection = CollectionFacade::make(PUBLISHED_TITLES_COLLECTION);
    $collection->sites($handles);
    if ($titleFormat !== null) {
        $collection->titleFormats($titleFormat);
    }
    $collection->save();

    return $handles[$siteIndex];
}

/**
 * Save an entry named "Clinic" with its events, and return its id.
 */
function publishedTitlesSave(string $slug, string $site, bool $published): string
{
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    $entry->collection(PUBLISHED_TITLES_COLLECTION);
    $entry->locale($site);
    $entry->slug($slug);
    $entry->published($published);
    $entry->data(['title' => 'Clinic', 'name' => 'Clinic']);
    $entry->save();

    /** @var string $id */
    $id = $entry->id();

    return $id;
}

/**
 * The stored title of a saved entry.
 */
function publishedTitlesTitle(string $id): mixed
{
    return mustBe(Statamic\Entries\Entry::class, Entry::find($id), 'entry')->get('title');
}

dataset('sites and title formats', [
    'first site, typed title' => [0, null],
    'second site, typed title' => [1, null],
    'first site, title format' => [0, '{{ disambiguate_title }}{{ name }}{{ /disambiguate_title }}'],
    'second site, title format' => [1, '{{ disambiguate_title }}{{ name }}{{ /disambiguate_title }}'],
]);

it('keeps the title of a published entry whose only namesake is unpublished', function (int $siteIndex, ?string $titleFormat): void {
    $site = publishedTitlesSite($siteIndex, $titleFormat);
    $hidden = publishedTitlesSave('hidden', $site, published: false);
    $visible = publishedTitlesSave('visible', $site, published: true);

    expect(publishedTitlesTitle($visible))->toBe('Clinic')
        ->and(publishedTitlesTitle($hidden))->toBe('Clinic');
})->with('sites and title formats');

it('numbers the second of two published entries', function (int $siteIndex, ?string $titleFormat): void {
    $site = publishedTitlesSite($siteIndex, $titleFormat);
    $first = publishedTitlesSave('first', $site, published: true);
    $second = publishedTitlesSave('second', $site, published: true);

    expect(publishedTitlesTitle($first))->toBe('Clinic')
        ->and(publishedTitlesTitle($second))->toBe('Clinic (2)');
})->with('sites and title formats');

it('numbers an entry when it is published, not when it is saved unpublished', function (int $siteIndex, ?string $titleFormat): void {
    $site = publishedTitlesSite($siteIndex, $titleFormat);
    $visible = publishedTitlesSave('visible', $site, published: true);
    $late = publishedTitlesSave('late', $site, published: false);

    expect(publishedTitlesTitle($late))->toBe('Clinic');

    $entry = mustBe(Statamic\Entries\Entry::class, Entry::find($late), 'entry');
    $entry->published(true);
    $entry->save();

    expect(publishedTitlesTitle($late))->toBe('Clinic (2)')
        ->and(publishedTitlesTitle($visible))->toBe('Clinic');
})->with('sites and title formats');
