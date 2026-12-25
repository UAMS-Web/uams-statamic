<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Statamic\Auth\File\User as FileUser;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Facades\User;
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
 * The listing runs in an isolated Stache with the source rebuilt from the
 * stored `search_index` value, so the probe record never reaches `content/`,
 * and the local driver writes its index files under a throwaway directory.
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
 * Rebuild the source in the isolated Stache with the stored index, and save
 * one probe record into it.
 *
 * @param  string  $handle  The taxonomy or collection handle
 * @param  string  $kind  `taxonomy` or `collection`
 * @param  string  $index  The index the stored YAML names
 */
function vocabularyWiringSeed(string $handle, string $kind, string $index): void
{
    if ($kind === 'taxonomy') {
        Taxonomy::make($handle)->title('Probe')->sites(['default'])->searchIndex($index)->save();

        Term::make()->taxonomy($handle)->slug('quasar-lantern')
            ->dataForLocale('default', ['title' => VOCABULARY_WIRING_TITLE])
            ->save();

        return;
    }

    Collection::make($handle)->title('Probe')->sites(['default'])->searchIndex($index)->save();

    Entry::make()->collection($handle)->locale('default')->slug('quasar-lantern')
        ->data(['title' => VOCABULARY_WIRING_TITLE])
        ->save();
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

    return array_values(array_map(static fn (array $row): string => (string) ($row['title'] ?? ''), $rows));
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
    vocabularyWiringSeed($handle, $kind, mustBeString(vocabularyWiringStoredIndex($handle, $kind), 'the stored search_index'));
    vocabularyWiringSignIn();

    expect(vocabularyWiringTitles(vocabularyWiringListingSearch($handle, $kind, VOCABULARY_WIRING_QUERY)))->toBe([VOCABULARY_WIRING_TITLE])
        ->and(str_contains(strtolower(VOCABULARY_WIRING_TITLE), strtolower(VOCABULARY_WIRING_QUERY)))->toBeFalse();
})->with(vocabularyWiringSources())->coversNothing();

it('finds nothing for the reversed words when the source names no index, so the hit above is the index', function (string $handle, string $kind): void {
    vocabularyWiringSeed($handle, $kind, '');
    vocabularyWiringSignIn();

    expect(vocabularyWiringTitles(vocabularyWiringListingSearch($handle, $kind, VOCABULARY_WIRING_QUERY)))->toBe([])
        ->and(vocabularyWiringTitles(vocabularyWiringListingSearch($handle, $kind, 'Quasar')))->toBe([VOCABULARY_WIRING_TITLE]);
})->with(vocabularyWiringSources())->coversNothing();
