<?php

declare(strict_types=1);

use App\Search\Loupe\SiteFilteredLoupeIndex;
use App\SearchTransformers\PageContentTransformer;
use Illuminate\Support\Collection as SupportCollection;
use Statamic\Contracts\Search\Searchable;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Search;
use Statamic\Facades\Term;
use Statamic\Search\PlainResult;
use Statamic\Taxonomies\Term as StatamicTerm;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

covers(PageContentTransformer::class);

/**
 * The text fields of the site search, over a real Loupe index (#2884).
 *
 * @command  php artisan test --compact tests/Feature/Search/SearchContentFieldTest.php
 */

/**
 * Save a published entry of a collection, without touching any search index.
 *
 * @param  array<string, mixed>  $data
 */
function searchContentEntry(string $collection, string $slug, array $data): StatamicEntry
{
    $pages = Collection::make($collection);
    $pages->routes("/{$collection}/{slug}");
    $pages->save();

    /** @var StatamicEntry $entry */
    $entry = Entry::make();
    $entry->collection($collection);
    $entry->slug($slug);
    $entry->published(true);
    $entry->data($data);
    $entry->saveQuietly();

    return $entry;
}

/**
 * The stored form of a rich text field holding one paragraph.
 *
 * @return list<array<string, mixed>>
 */
function searchContentParagraph(string $text): array
{
    return [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]];
}

/** The reference a search hit names an entry by. */
function searchContentReference(StatamicEntry $entry): string
{
    return 'entry::'.mustBeString($entry->id(), 'the entry id');
}

/**
 * The references of the entries a search of the rebuilt `default` index finds.
 *
 * @return list<string>
 */
function searchContentHits(string $query): array
{
    $index = mustBe(SiteFilteredLoupeIndex::class, Search::index('default'), 'the default search index');
    $index->update();

    $builder = $index->search($query);
    $builder->withoutData();

    $hits = mustBe(SupportCollection::class, $builder->get(), 'the search hits');

    return array_values($hits
        ->map(fn (mixed $hit): string => mustBeString(mustBe(PlainResult::class, $hit, 'a hit')->getRawResult()['reference'] ?? null, 'the hit reference'))
        ->all());
}

it('finds an entry by a phrase that only its `content` holds', function (string $collection): void {
    $entry = searchContentEntry($collection, 'sickbay', ['title' => 'Sickbay', 'content' => searchContentParagraph('Vulcan shingles clinic')]);
    searchContentEntry($collection, 'bridge', ['title' => 'Bridge', 'content' => searchContentParagraph('Helm and navigation')]);

    expect(searchContentHits('shingles'))->toBe([searchContentReference($entry)]);
})->with(['clinical_expertise', 'pages']);

it('still finds an entry by a phrase that only a page builder block holds', function (): void {
    $entry = searchContentEntry('clinical_expertise', 'sickbay', ['title' => 'Sickbay', 'page_builder' => [
        ['id' => 'block-1', 'type' => 'uamsweb_block_content', 'enabled' => true, 'content' => searchContentParagraph('Vulcan shingles clinic')],
    ]]);
    searchContentEntry('clinical_expertise', 'bridge', ['title' => 'Bridge']);

    expect(searchContentHits('shingles'))->toBe([searchContentReference($entry)]);
});

it('keeps finding an article of another collection by its title only', function (): void {
    $article = searchContentEntry('knowledge_bases', 'sickbay', ['title' => 'Sickbay', 'content' => searchContentParagraph('Vulcan shingles clinic')]);

    expect(searchContentHits('shingles'))->toBe([])
        ->and(searchContentHits('sickbay'))->toBe([searchContentReference($article)]);
});

it('adds nothing for an item that is not an entry', function (): void {
    /** @var StatamicTerm $term */
    $term = Term::make('sickbay');
    $term->taxonomy('pages');

    expect((new PageContentTransformer)->handle('Vulcan shingles clinic', 'content', mustBe(Searchable::class, $term->in('default'), 'the term')))->toBe(['content' => null]);
});

it('matches the collection strictly, so a handle only loosely equal to a listed one adds nothing', function (): void {
    // `true == 'pages'` holds under loose comparison
    $entry = Mockery::mock(StatamicEntry::class);
    $entry->shouldReceive('collectionHandle')->andReturn(true);

    expect((new PageContentTransformer)->handle('Vulcan shingles clinic', 'content', $entry))->toBe(['content' => null]);
});
