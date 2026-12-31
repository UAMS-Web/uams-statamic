<?php

declare(strict_types=1);

use App\Services\Seo\PaginatedCanonical;
use App\Tags\PostsFeedUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Antlers;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\Tree;
use Tests\Support\ContentSubmodule;
use Tests\Support\EntriesTermsAndTreesIsolatedTestCase;
use UAMSWeb\Aether\Shared\Contracts\DepartmentHubOrganizationLookup;

use function Pest\Laravel\get;
use function Pest\Laravel\withoutVite;

uses(EntriesTermsAndTreesIsolatedTestCase::class);
covers(PaginatedCanonical::class, PostsFeedUrl::class);

/**
 * What search engines and feed readers get from the head: the search page's robots tag
 * (#2590), the canonical URL of a later page of a listing (#2591) and the posts feed
 * link (#2592).
 *
 * @command  php artisan test --compact tests/Feature/Seo/SearchAndPreviewTagsTest.php
 */

/**
 * Publish a post on a site.
 */
function postForFeed(string $site): void
{
    /** @var EntryInstance $post */
    $post = Entry::make();
    $post->collection('posts');
    $post->locale($site);
    $post->published(true);
    $post->date('2026-02-01');
    $post->slug('zz-feed-discovery-post-'.$site);
    $post->data(['title' => 'ZZ Feed Discovery Post']);
    $post->saveQuietly();
}

/**
 * Delete every post, so that no site has one.
 */
function withoutPosts(): void
{
    /** @var EntryQueryBuilder $query */
    $query = Entry::query();
    $query->where('collection', 'posts');
    /** @var SupportCollection<int, EntryInstance> $posts */
    $posts = $query->get();

    foreach ($posts as $post) {
        $post->deleteQuietly();
    }
}

/**
 * Save an entry of a collection.
 *
 * @param  array<string, mixed>  $data
 */
function savedEntry(string $collection, string $slug, array $data): EntryInstance
{
    /** @var EntryInstance $entry */
    $entry = Entry::make();
    $entry->collection($collection);
    $entry->slug($slug);
    $entry->data($data);
    $entry->save();

    return $entry;
}

/**
 * Render the canonical partial for a request carrying the given query string.
 *
 * @param  array<string, mixed>  $context
 */
function canonicalForQuery(string $query, array $context): string
{
    app()->instance('request', Request::create('http://x.test/news'.$query));

    return trim((string) Antlers::parse(
        '{{ partial:aether-seo::canonical }}',
        ['permalink' => 'https://x.test/news'] + $context,
        true
    ));
}

it('keeps the search results page out of search engines', function (string $url): void {
    withoutVite();
    stubEmptySearchIndex();

    get($url)->assertOk()->assertSee('<meta name="robots" content="noindex">', false);
})->with(['/search', '/search?q=kirk', '/health/search', '/health/search?q=kirk']);

it('leaves an ordinary page to search engines, and links the feed there once the site has a post', function (): void {
    if (! Collection::findByHandle('posts') || ! Collection::findByHandle('post_categories')) {
        ContentSubmodule::reportMissing('posts and post_categories collection config');
    }

    withoutVite();
    withoutPosts();

    // A structured collection takes its addresses from its tree
    /** @var EntryInstance $page */
    $page = Entry::make();
    $page->collection('post_categories');
    $page->locale('default');
    $page->slug('zz-head-tags');
    $page->data(['title' => 'ZZ Head Tags']);
    $page->saveQuietly();

    /** @var StatamicCollection $collection */
    $collection = Collection::findByHandle('post_categories');
    /** @var CollectionStructure $structure */
    $structure = $collection->structure();
    /** @var Tree $tree */
    $tree = $structure->in('default');
    $tree->tree([['entry' => $page->id()]]);
    $tree->save();

    $url = mustBeString($page->url(), 'the page address');

    expect((string) get($url)->assertOk()->getContent())
        ->toContain('ZZ Head Tags')
        ->not->toContain('name="robots"')
        ->not->toContain('application/rss+xml');

    postForFeed('default');

    expect((string) get($url)->assertOk()->getContent())
        ->toMatch('#<link rel="alternate" type="application/rss\+xml" title="[^"]+" href="https?://[^/"]+/feed\.xml">#');
});

it('gives a later page of a listing its own canonical URL', function (string $template): void {
    expect(canonicalForQuery('?page=2', ['current_template' => $template]))
        ->toBe('<link rel="canonical" href="https://x.test/news?page=2">');
})->with(['posts/index', 'pages/department_hub']);

it('gives a later page of a term archive its own canonical URL', function (): void {
    $archive = Collection::make('post_tags');

    expect(canonicalForQuery('?page=3&utm_source=x', ['collection' => $archive]))
        ->toBe('<link rel="canonical" href="https://x.test/news?page=3">');
});

it('keeps the bare address for page 1, a bad page number and a page that lists nothing', function (string $query, string $template): void {
    expect(canonicalForQuery($query, ['current_template' => $template]))
        ->toBe('<link rel="canonical" href="https://x.test/news">');
})->with([
    'no page' => ['', 'posts/index'],
    'page 1' => ['?page=1', 'posts/index'],
    'not a number' => ['?page=two', 'posts/index'],
    'negative' => ['?page=-2', 'posts/index'],
    'an array' => ['?page[]=2', 'posts/index'],
    'not a listing' => ['?page=2', 'default'],
]);

it('keeps the bare address for a filtered listing', function (string $query, string $template): void {
    expect(canonicalForQuery($query, ['current_template' => $template]))
        ->toBe('<link rel="canonical" href="https://x.test/news">');
})->with([
    'by category' => ['?category=research&page=2', 'posts/index'],
    'by tag' => ['?tag=research&page=2', 'posts/index'],
    'the hub template on a site that is no hub' => ['?tag=research&page=2', 'pages/department_hub'],
]);

it('gives a later page of an add-on archive its own canonical URL', function (string $query, string $template): void {
    expect(canonicalForQuery($query, ['current_template' => $template]))
        ->toBe('<link rel="canonical" href="https://x.test/news?page=2">');
})->with([
    'classifieds' => ['?page=2', 'classifieds/index'],
    'areas of expertise' => ['?page=2', 'clinical_expertise/index'],
    'locations' => ['?page=2', 'clinical_locations/index'],
    'resources' => ['?page=2', 'clinical_resources/index'],
    'an empty filter form' => ['?q=&region=&type=&expertise=&sort=title_asc&page=2', 'clinical_locations/index'],
    'the default sort' => ['?sort=newest&page=2', 'clinical_resources/index'],
    'providers' => ['?page=2', 'people/provider/index'],
    'providers by name from A' => ['?sort=name-asc&page=2', 'people/provider/index'],
]);

it('keeps the bare address for a narrowed or reordered add-on archive', function (string $query, string $template): void {
    expect(canonicalForQuery($query, ['current_template' => $template]))
        ->toBe('<link rel="canonical" href="https://x.test/news">');
})->with([
    'an expertise search' => ['?q=heart&page=2', 'clinical_expertise/index'],
    'a region' => ['?region=central&page=2', 'clinical_locations/index'],
    'locations in an area of expertise' => ['?expertise=cardiology&page=2', 'clinical_locations/index'],
    'locations of two regions' => ['?region[]=central&region[]=northwest&page=2', 'clinical_locations/index'],
    'locations from Z' => ['?sort=title_desc&page=2', 'clinical_locations/index'],
    'a resource type' => ['?type=video&page=2', 'clinical_resources/index'],
    'a provider' => ['?provider=leonard-mccoy&page=2', 'clinical_resources/index'],
    'oldest resources first' => ['?sort=oldest&page=2', 'clinical_resources/index'],
    'resources for a condition' => ['?condition=asthma&page=2', 'clinical_resources/index'],
    'resources for a treatment' => ['?treatment=biopsy&page=2', 'clinical_resources/index'],
    'a provider search' => ['?q=mccoy&page=2', 'people/provider/index'],
    'providers under a letter' => ['?alpha=M&page=2', 'people/provider/index'],
    'providers in two languages' => ['?language[]=spanish&language[]=french&page=2', 'people/provider/index'],
    'providers from Z' => ['?sort=name-desc&page=2', 'people/provider/index'],
]);

it('follows the locations directory block onto its later pages', function (int $locations, array $block, string $expected): void {
    foreach (['clinical_locations', 'pages'] as $handle) {
        $collection = Collection::make($handle);
        $collection->title($handle);
        $collection->save();
    }

    foreach (range(1, $locations) as $number) {
        savedEntry('clinical_locations', 'location-'.$number, ['title' => 'Location '.$number]);
    }

    $page = savedEntry('pages', 'directory', ['page_builder' => [[
        'type' => 'uamsweb_block_fad_locations',
        'block_heading' => 'Locations',
        'background_color' => 'bg-auto',
        ...$block,
    ]]]);

    expect(canonicalForQuery('?page=2', ['id' => $page->id()]))
        ->toBe('<link rel="canonical" href="'.$expected.'">');
})->with([
    'a second page of cards' => [13, [], 'https://x.test/news?page=2'],
    'twelve locations' => [12, [], 'https://x.test/news'],
    'the table form' => [13, ['layout' => 'table'], 'https://x.test/news'],
    'a disabled block' => [13, ['enabled' => false], 'https://x.test/news'],
]);

it('keeps the bare address on a department hub, which lists nothing in pages', function (): void {
    app()->instance(DepartmentHubOrganizationLookup::class, new class implements DepartmentHubOrganizationLookup
    {
        #[Override]
        public function organization(string $siteHandle): EntryInstance
        {
            return new EntryInstance;
        }
    });

    expect(canonicalForQuery('?page=2', ['current_template' => 'pages/department_hub']))
        ->toBe('<link rel="canonical" href="https://x.test/news">');
});

it('names the feed of a site with a published post, and none without one', function (): void {
    if (! Collection::findByHandle('posts')) {
        ContentSubmodule::reportMissing('posts collection config');
    }

    $render = fn (): string => trim((string) Antlers::parse('{{ posts_feed_url }}', [], true));

    withoutPosts();

    expect($render())->toBe('');

    postForFeed('default');

    expect($render())->toEndWith('/feed.xml');

    // Another site counts only its own posts, and names its own feed
    Site::setCurrent('health');

    expect($render())->toBe('');

    postForFeed('health');

    expect($render())->toEndWith('/health/feed.xml');
});
