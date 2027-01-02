<?php

declare(strict_types=1);

use App\Scopes\ExcludeNonSearchableCollections;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use MityDigital\Sitemapamic\Data\Source;
use MityDigital\Sitemapamic\Models\SitemapamicUrl;
use MityDigital\Sitemapamic\Support\Content\SourceResolver;
use MityDigital\Sitemapamic\Support\Content\UrlIterator;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Entries\EntryCollection;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Search;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Globals\Variables;
use Statamic\Search\Index;
use Statamic\Search\Searchables;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\Tree;
use Tests\Support\EntriesTermsAndTreesIsolatedTestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

use function Pest\Laravel\get;
use function Pest\Laravel\withoutVite;

// Entries, terms and trees isolated: each case saves a collection's route and entries.
uses(EntriesTermsAndTreesIsolatedTestCase::class);

covers(ExcludeNonSearchableCollections::class);

/*
|--------------------------------------------------------------------------
| The public pages of conditions and treatments, on and off (#2996)
|--------------------------------------------------------------------------
|
| The route of `clinical_conditions` and `clinical_services` is the only switch
| for their public pages (#2995). Every check below runs twice, with the route
| and without it, and changes nothing else between the two.
|
| @command php artisan test --compact tests/Feature/ConditionAndTreatmentPagesTest.php
*/

/** The schema template that prints a provider, with the conditions and treatments under `knowsAbout`. */
const CONDITION_PAGES_PERSON_TEMPLATE = '430ada55-4f2e-4dab-907f-4d51fbbe26bc';

dataset('condition pages', [
    'conditions, with pages' => ['clinical_conditions', 'clinical_condition', 'condition', true],
    'conditions, without pages' => ['clinical_conditions', 'clinical_condition', 'condition', false],
    'treatments, with pages' => ['clinical_services', 'clinical_service', 'treatment', true],
    'treatments, without pages' => ['clinical_services', 'clinical_service', 'treatment', false],
]);

/**
 * Give a collection its route, or take it away, and nothing else.
 */
function switchConditionPages(string $collection, string $segment, bool $on): void
{
    $item = mustBe(Collection::class, CollectionFacade::findByHandle($collection), $collection);
    $item->template('condition-pages-probe');
    $item->routes($on ? "/{$segment}/{slug}" : null);
    $item->save();
    Blink::flush();
}

/**
 * Save a published entry on a site.
 *
 * @param  array<string, mixed>  $data
 */
function conditionPagesEntry(string $collection, string $blueprint, string $slug, array $data = [], string $site = 'health'): EntryInstance
{
    $entry = mustBe(EntryInstance::class, Entry::make(), 'the entry');
    $entry->id("condition-pages-{$slug}");
    $entry->collection($collection);
    $entry->blueprint($blueprint);
    $entry->locale($site);
    $entry->slug($slug);
    $entry->published(true);
    $entry->data(['title' => "Title of {$slug}", ...$data]);
    $entry->saveQuietly();
    Blink::flush();

    return $entry;
}

/**
 * Save an area of expertise at the root of its tree, and return its address.
 */
function conditionPagesArea(string $slug): string
{
    $area = conditionPagesEntry('clinical_expertise', 'clinical_expertise', $slug);
    $structure = mustBe(
        CollectionStructure::class,
        mustBe(Collection::class, CollectionFacade::findByHandle('clinical_expertise'), 'the areas')->structure(),
        'the structure of the areas',
    );
    $tree = mustBe(Tree::class, $structure->in('health'), 'the tree of the areas');
    $tree->tree([['entry' => $area->id()]]);
    $tree->save();
    Blink::flush();

    return mustBeString($area->absoluteUrl(), 'the address of the area');
}

/**
 * Put one redirect rule in the site's list for this test. Only the cached copy changes,
 * because the file is shared with every other test process.
 */
function conditionPagesStoredRule(string $source, string $target): void
{
    $set = mustBe(Statamic\Globals\GlobalSet::class, GlobalSet::findByHandle('redirects'), 'the redirects global');
    $variables = mustBe(Variables::class, $set->in('default'), 'the stored redirects');
    $variables->data(['redirects' => [[
        'id' => 'condition-pages-rule',
        'type' => 'redirect',
        'enabled' => true,
        'status' => 'approved',
        'source' => $source,
        'use_regex' => false,
        'target_type' => 'url',
        'target_url' => $target,
        'response' => '301',
        'order' => 10,
    ]]]);

    Stache::cacheStore()->forever('stache::items::global-variables::redirects::default', $variables);
    Blink::flush();
}

beforeEach(function (): void {
    withoutVite();
    useProductionJsonLdFragmentCacheRegime();

    // The page templates come with `aether-clinical`; a bare one is enough to tell a page from a 404
    $views = sys_get_temp_dir().'/condition-pages-'.getmypid();
    File::ensureDirectoryExists($views);
    File::put("{$views}/condition-pages-probe.antlers.html", '<p>Probe page of {{ slug }}</p>');
    View::addLocation($views);
});

afterEach(function (): void {
    File::deleteDirectory(sys_get_temp_dir().'/condition-pages-'.getmypid());
});

it('answers an old address with the page, or with a redirect to the area of expertise', function (string $collection, string $blueprint, string $segment, bool $on): void {
    $area = conditionPagesArea('xenobiology');
    conditionPagesEntry($collection, $blueprint, 'space-fever', ['clinical_expertise' => ['condition-pages-xenobiology']]);
    switchConditionPages($collection, $segment, $on);

    $response = get("/health/{$segment}/space-fever");

    if ($on) {
        // WordPress prints no structured data on these pages
        expect(mustBeString($response->assertOk()->getContent(), 'the page'))
            ->toContain('Probe page of space-fever')
            ->not->toContain('application/ld+json');

        return;
    }

    $response->assertStatus(301);
    expect(mustBeString($response->headers->get('Location'), 'the redirect target'))->toMatch('~^'.preg_quote($area, '~').'/?\?~');
})->with('condition pages');

it('uses a stored redirect for an old address only while there is no page', function (string $collection, string $blueprint, string $segment, bool $on): void {
    conditionPagesEntry($collection, $blueprint, 'space-fever');
    conditionPagesStoredRule("/{$segment}/space-fever", 'https://example.com/stored-rule');
    switchConditionPages($collection, $segment, $on);

    $response = get("/health/{$segment}/space-fever");

    $on
        ? $response->assertOk()->assertSee('Probe page of space-fever')
        : $response->assertRedirect('https://example.com/stored-rule');
})->with('condition pages');

it('has the entry in the site search only while it has a page', function (string $collection, string $blueprint, string $segment, bool $on): void {
    // The `searchable` switch of these entries is about the related areas of expertise, not their own page
    $entry = conditionPagesEntry($collection, $blueprint, 'space-fever', ['searchable' => false]);
    switchConditionPages($collection, $segment, $on);

    // A full build of the index
    $query = mustBe(EntryQueryBuilder::class, Entry::query(), 'the entry query');
    (new ExcludeNonSearchableCollections)->apply($query, []);
    $query->where('id', $entry->id());

    // The check that one saved entry goes through
    $index = mustBe(Index::class, Search::index('default'), 'the site search index');

    expect($query->count())->toBe($on ? 1 : 0)
        ->and(mustBe(Searchables::class, $index->searchables(), 'what the index holds')->contains($entry))->toBe($on);
})->with('condition pages');

it('lists the address in the sitemap only while the entry has a page', function (string $collection, string $blueprint, string $segment, bool $on): void {
    $entry = conditionPagesEntry($collection, $blueprint, 'space-fever');
    switchConditionPages($collection, $segment, $on);

    $site = mustBe(Statamic\Sites\Site::class, Site::get('health'), 'the health site');
    Site::setCurrent('health');

    $addresses = collect(app(SourceResolver::class)->resolve($site))
        ->filter(fn (Source $source): bool => $source->isCollection() && $source->collection === $collection)
        ->flatMap(fn (Source $source): array => collect(app(UrlIterator::class)->forSource($source))
            ->map(fn (SitemapamicUrl $url): string => $url->loc)
            ->all())
        ->values()
        ->all();

    expect($addresses)->toBe($on ? [mustBe(EntryInstance::class, Entry::find($entry->id()), 'the saved entry')->absoluteUrl()] : []);
})->with('condition pages');

it('gives the address in the structured data of a provider only while the entry has a page', function (string $collection, string $blueprint, string $segment, bool $on): void {
    $entry = conditionPagesEntry($collection, $blueprint, 'space-fever');
    switchConditionPages($collection, $segment, $on);

    $field = $collection === 'clinical_conditions' ? 'transitive_conditions' : 'transitive_services';
    CollectionFacade::computed('people', $field, fn (): EntryCollection => EntryCollection::make([Entry::find($entry->id())]));
    $person = conditionPagesEntry('people', 'person', 'leonard-mccoy', site: 'default');

    $node = mustBeArray(app(SchemaOutputService::class)->buildStandaloneSchemaObjectNode(CONDITION_PAGES_PERSON_TEMPLATE, $person), 'the person node');
    // One topic prints as an object of its own, several as a list
    $topics = mustBeArray($node['knowsAbout'] ?? null, 'the topics of the person');
    $ids = array_column(isset($topics['@id']) ? [$topics] : $topics, '@id');
    $address = mustBe(EntryInstance::class, Entry::find($entry->id()), 'the saved entry')->absoluteUrl();

    expect($ids)->toHaveCount(1);
    $id = mustBeString($ids[0] ?? null, 'the id of the topic');

    if ($on) {
        expect($id)->toBe($address)->toEndWith("/health/{$segment}/space-fever");

        return;
    }

    expect($address)->toBeNull()
        ->and($id)->not->toContain("/{$segment}");
})->with('condition pages');
