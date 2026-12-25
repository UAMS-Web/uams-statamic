<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Statamic\Auth\File\User as FileUser;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Facades\User;
use Statamic\Taxonomies\Taxonomy as ConcreteTaxonomy;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\StacheIsolatedTestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

/**
 * Wires the 17 vocabulary search indexes to the Control Panel listing search of
 * the taxonomy or collection each one indexes (UAMS-Web/uams-statamic#2236).
 *
 * Statamic's term and entry listings search through an index only when the
 * source names one as `search_index` in its YAML; otherwise they run a title
 * `like` search and the index of the same name is never read. Each source here
 * now names its index, and these tests show both halves: the stored YAML in
 * `content/` names the index, and the listing search, driven through the
 * Control Panel route with the index's real configuration, finds a record by
 * its words in reverse order, which a title `like` search cannot.
 *
 * The listing runs in an isolated Stache against a probe source searched by a
 * copy of the stored index's configuration, so the probe record never reaches
 * `content/` or a real handle, and the local driver writes its index files
 * under a throwaway directory.
 *
 * @command  php artisan test --compact tests/Feature/Search/VocabularySearchIndexWiringTest.php
 */
uses(StacheIsolatedTestCase::class);

/**
 * The probe record's title: two words, so the reversed query below matches
 * every word through the index but is not a substring of the title.
 */
const VOCABULARY_WIRING_TITLE = 'Quasar Lantern';

/**
 * What the editor types: the title's words in reverse order.
 */
const VOCABULARY_WIRING_QUERY = 'Lantern Quasar';

/**
 * Each wired source and whether it is a taxonomy or a collection.
 *
 * @return array<string, array{string, string}>
 */
function vocabularyWiringSources(): array
{
    return [
        'audio_series' => ['audio_series', 'taxonomy'],
        'google_business_profile_categories' => ['google_business_profile_categories', 'taxonomy'],
        'location_types' => ['location_types', 'taxonomy'],
        'logos_item_categories' => ['logos_item_categories', 'collection'],
        'logos_item_labels' => ['logos_item_labels', 'collection'],
        'other_specialties' => ['other_specialties', 'taxonomy'],
        'people_groups' => ['people_groups', 'collection'],
        'portals' => ['portals', 'taxonomy'],
        'post_categories' => ['post_categories', 'collection'],
        'post_tags' => ['post_tags', 'collection'],
        'recognition_lists' => ['recognition_lists', 'collection'],
        'research_specialties_acgme' => ['research_specialties_acgme', 'taxonomy'],
        'research_specialties_non_accredited' => ['research_specialties_non_accredited', 'taxonomy'],
        'residency_years' => ['residency_years', 'taxonomy'],
        'specialties_acgme' => ['specialties_acgme', 'taxonomy'],
        'specialties_aoa' => ['specialties_aoa', 'taxonomy'],
        'video_series' => ['video_series', 'taxonomy'],
    ];
}

/**
 * Read the `search_index` a source's stored YAML names.
 *
 * Read from `content/` directly, since the isolated Stache cannot see it.
 *
 * @param  string  $handle  The taxonomy or collection handle
 * @param  string  $kind  `taxonomy` or `collection`
 * @return mixed The stored value, or null when the key is absent
 */
function vocabularyWiringStoredIndex(string $handle, string $kind): mixed
{
    $directory = $kind === 'taxonomy' ? 'taxonomies' : 'collections';
    $path = base_path("content/{$directory}/{$handle}.yaml");

    expect(File::exists($path))->toBeTrue("content/{$directory}/{$handle}.yaml exists");

    $data = Yaml::parse(File::get($path));

    return is_array($data) ? ($data['search_index'] ?? null) : null;
}

/**
 * Stand up a probe source in the isolated Stache searched by a probe copy of
 * the stored index, and save one probe record into it.
 *
 * The probe copy keeps the real index's driver, fields and transformers and
 * points its searchables at the probe source, so the listing search runs the
 * real index configuration without saving a record under a real handle.
 *
 * @param  string  $handle  The taxonomy or collection handle
 * @param  string  $kind  `taxonomy` or `collection`
 * @param  string|null  $index  The index the stored YAML names, or null for none
 * @return string The probe source's handle
 */
function vocabularyWiringSeed(string $handle, string $kind, ?string $index): string
{
    $probe = $handle.'_wiring_probe';

    if ($index !== null) {
        $config = config("statamic.search.indexes.{$index}");
        expect($config)->toBeArray("the {$index} index is configured");

        /** @var array<string, mixed> $config */
        $config['searchables'] = "{$kind}:{$probe}";
        config()->set("statamic.search.indexes.{$probe}", $config);
    }

    if ($kind === 'taxonomy') {
        $taxonomy = mustBe(ConcreteTaxonomy::class, Taxonomy::make($probe), 'the probe taxonomy');
        $taxonomy->title('Vocabulary Wiring Probe');

        if ($index !== null) {
            $taxonomy->searchIndex($probe);
        }

        $taxonomy->save();

        $term = mustBe(TaxonomyTerm::class, Term::make(), 'a concrete term');
        $term->taxonomy($probe);
        $term->slug('quasar-lantern');
        $term->set('title', VOCABULARY_WIRING_TITLE);
        $term->save();

        return $probe;
    }

    $collection = Collection::make($probe);
    $collection->title('Vocabulary Wiring Probe');

    if ($index !== null) {
        $collection->searchIndex($probe);
    }

    $collection->save();

    $entry = mustBe(ConcreteEntry::class, Entry::make(), 'a concrete entry');
    $entry->collection($probe);
    $entry->locale('default');
    $entry->slug('quasar-lantern');
    $entry->data(['title' => VOCABULARY_WIRING_TITLE]);
    $entry->save();

    return $probe;
}

/**
 * Sign in as a super user, so the listing's view permission passes.
 */
function vocabularyWiringSignIn(): void
{
    $user = mustBe(FileUser::class, User::make(), 'a super user');
    $user->email('vocabulary-wiring@example.com');
    $user->makeSuper();
    $user->save();

    actingAs($user);
}

/**
 * Search the source's Control Panel listing, as typing in its search box does.
 *
 * @param  string  $handle  The taxonomy or collection handle
 * @param  string  $kind  `taxonomy` or `collection`
 * @param  string  $search  What the editor typed
 * @return TestResponse<Response> The listing response
 */
function vocabularyWiringListingSearch(string $handle, string $kind, string $search): TestResponse
{
    $route = $kind === 'taxonomy'
        ? cp_route('taxonomies.terms.index', $handle)
        : cp_route('collections.entries.index', $handle);

    return getJson(mustBeString($route, 'the listing route').'?'.http_build_query(['search' => $search]));
}

/**
 * The titles a listing response holds.
 *
 * @param  TestResponse<Response>  $response  The listing response
 * @return list<string>
 */
function vocabularyWiringTitles(TestResponse $response): array
{
    $response->assertOk();

    /** @var list<array{title?: mixed}> $rows */
    $rows = $response->json('data') ?? [];

    return array_map(static fn (array $row): string => is_string($row['title'] ?? null) ? $row['title'] : '', $rows);
}

beforeEach(function (): void {
    // Keep the local driver's index files out of storage/statamic/search
    config()->set('statamic.search.drivers.local.path', storage_path('framework/testing/vocabulary-wiring-search/'.uniqid('', true)));
});

it('names the index of the same name as the source\'s search index', function (string $handle, string $kind): void {
    expect(vocabularyWiringStoredIndex($handle, $kind))->toBe($handle)
        ->and(config("statamic.search.indexes.{$handle}"))->toBeArray();
})->with(vocabularyWiringSources())->coversNothing();

it('finds a record through the index that a title like search does not', function (string $handle, string $kind): void {
    $probe = vocabularyWiringSeed($handle, $kind, mustBeString(vocabularyWiringStoredIndex($handle, $kind), 'the stored search_index'));
    vocabularyWiringSignIn();

    expect(vocabularyWiringTitles(vocabularyWiringListingSearch($probe, $kind, VOCABULARY_WIRING_QUERY)))->toBe([VOCABULARY_WIRING_TITLE])
        ->and(str_contains(strtolower(VOCABULARY_WIRING_TITLE), strtolower(VOCABULARY_WIRING_QUERY)))->toBeFalse();
})->with(vocabularyWiringSources())->coversNothing();

it('finds nothing for the reversed words when the source names no index, so the hit above is the index', function (string $handle, string $kind): void {
    $probe = vocabularyWiringSeed($handle, $kind, null);
    vocabularyWiringSignIn();

    expect(vocabularyWiringTitles(vocabularyWiringListingSearch($probe, $kind, VOCABULARY_WIRING_QUERY)))->toBe([])
        ->and(vocabularyWiringTitles(vocabularyWiringListingSearch($probe, $kind, 'Quasar')))->toBe([VOCABULARY_WIRING_TITLE]);
})->with(vocabularyWiringSources())->coversNothing();
