<?php

declare(strict_types=1);

use App\SearchTransformers\AlternateNameTransformer;
use Illuminate\Support\Collection;
use Statamic\Facades\Search;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Search\Comb\Index as CombIndex;
use Statamic\Search\Index;
use Statamic\Search\QueryBuilder;
use Statamic\Search\Result;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Taxonomy as ConcreteTaxonomy;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use Tests\Support\StacheIsolatedTestCase;

/**
 * The `fields_of_study` search index finds a field of study by its CIP code, by each of its
 * alternate names and by its title (UAMS-Web/uams-statamic#2290).
 *
 * Each test builds an index from the `fields`, `transformers` and driver of the configured
 * `fields_of_study` index, read from config at run time, over a probe taxonomy with one term.
 * The probe keeps the build to that term, and a handle unique to the test keeps the index
 * file apart from any other worker's.
 *
 * @command  php artisan test --compact tests/Feature/Config/FieldsOfStudySearchIndexTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(AlternateNameTransformer::class);

/**
 * Taxonomy handle for the probe vocabulary.
 */
const FOS_PROBE_TAXONOMY = 'fields_of_study_probe';

/**
 * The probe term's title, CIP code and alternate names.
 */
const FOS_PROBE_TITLE = 'Kinesiology and Exercise Science';

const FOS_PROBE_CIP = '31.0505';

/**
 * The probe term's slug.
 */
const FOS_PROBE_SLUG = 'kinesiology-and-exercise-science';

const FOS_PROBE_ALTERNATES = ['Human Movement Studies', 'Exercise Physiology'];

/**
 * A word stored on an alternate-name row under a key other than `text`, which no title, code or name carries.
 */
const FOS_PROBE_ROW_EXTRA = 'marmalade';

beforeEach(function (): void {
    $taxonomy = mustBe(ConcreteTaxonomy::class, Taxonomy::make(FOS_PROBE_TAXONOMY), 'the probe taxonomy');
    $taxonomy->title('Fields of Study Probe');
    $taxonomy->save();

    $term = Term::make();

    if (! $term instanceof TaxonomyTerm) {
        throw new RuntimeException('Term::make() did not return a concrete term');
    }

    // Store the alternate names the way the replicator does, one `text` row per name. Each row also carries a
    // `note` key: the local driver already drops `id` and `type` from nested rows, so only a key the
    // transformer skips and the driver keeps shows what the transformer does. Stored rows carry no such key
    // today, so this part of the fixture is synthetic
    $term->taxonomy(FOS_PROBE_TAXONOMY);
    $term->slug(FOS_PROBE_SLUG);
    $term->set('title', FOS_PROBE_TITLE);
    $term->set('cip_code_query', true);
    $term->set('cip_code', FOS_PROBE_CIP);
    $term->set('alternate_name', array_map(
        static fn (string $name): array => ['id' => md5($name), 'type' => 'new_set', 'text' => $name, 'note' => FOS_PROBE_ROW_EXTRA],
        FOS_PROBE_ALTERNATES,
    ));
    $term->save();
});

afterEach(function (): void {
    foreach (fieldsOfStudyProbeHandles() as $handle) {
        $index = Search::index($handle);

        if ($index instanceof CombIndex) {
            $index->deleteIndex();
        }
    }

    fieldsOfStudyProbeHandles(reset: true);
});

/**
 * The handles of the probe indexes built by the current test, so each can be deleted after it.
 *
 * @param  string|null  $add  A handle to record
 * @param  bool  $reset  Whether to forget every recorded handle
 * @return list<string>
 */
function fieldsOfStudyProbeHandles(?string $add = null, bool $reset = false): array
{
    /** @var list<string> $handles */
    static $handles = [];

    if ($reset) {
        $handles = [];
    }

    if ($add !== null) {
        $handles[] = $add;
    }

    return $handles;
}

/**
 * Build an index over the probe taxonomy from the configured `fields_of_study` index.
 *
 * @param  bool  $withTransformers  Whether to keep the configured transformers
 * @return string The handle of the built index
 */
function fieldsOfStudyProbeIndex(bool $withTransformers = true): string
{
    /** @var array{driver: string, fields: list<string>, transformers?: array<string, class-string>} $configured */
    $configured = config('statamic.search.indexes.fields_of_study');

    $handle = 'fields_of_study_probe_'.str_replace('.', '_', uniqid('', true));

    config()->set('statamic.search.indexes.'.$handle, [
        'driver' => $configured['driver'],
        'searchables' => 'taxonomy:'.FOS_PROBE_TAXONOMY,
        'fields' => $configured['fields'],
        'transformers' => $withTransformers ? ($configured['transformers'] ?? []) : [],
    ]);

    fieldsOfStudyProbeHandles(add: $handle);

    mustBe(Index::class, Search::index($handle), 'the probe search index')->update();

    return $handle;
}

/**
 * Search an index and return the slugs of the terms it finds.
 *
 * @param  string  $handle  Index handle
 * @param  string  $query  Search text
 * @return list<string>
 */
function fieldsOfStudyProbeSearch(string $handle, string $query): array
{
    $index = mustBe(Index::class, Search::index($handle), 'the probe search index');

    $index->ensureExists();

    /** @var Collection<int, Result> $results */
    $results = mustBe(QueryBuilder::class, $index->search($query), 'the probe search query')->get();

    return array_values($results
        ->map(static fn (Result $result): string => mustBeString(
            mustBe(LocalizedTerm::class, $result->getSearchable(), 'a probe search result')->slug(),
            'a probe term slug',
        ))
        ->all());
}

it('indexes the title, the CIP code and the alternate names, with the alternate names flattened', function (): void {
    /** @var array{fields: list<string>, transformers: array<string, class-string>} $configured */
    $configured = config('statamic.search.indexes.fields_of_study');

    expect($configured['fields'])->toBe(['title', 'cip_code', 'alternate_name'])
        ->and($configured['transformers'])->toBe(['alternate_name' => AlternateNameTransformer::class]);
});

it('finds a field of study by its CIP code', function (): void {
    expect(fieldsOfStudyProbeSearch(fieldsOfStudyProbeIndex(), FOS_PROBE_CIP))
        ->toBe([FOS_PROBE_SLUG]);
});

it('finds a field of study by each alternate name and by its title', function (string $query): void {
    expect(fieldsOfStudyProbeSearch(fieldsOfStudyProbeIndex(), $query))
        ->toBe([FOS_PROBE_SLUG]);
})->with([
    'the first alternate name' => [FOS_PROBE_ALTERNATES[0]],
    'the second alternate name' => [FOS_PROBE_ALTERNATES[1]],
    'the title' => [FOS_PROBE_TITLE],
]);

it('indexes only the text of each alternate-name row through the transformer', function (): void {
    expect(fieldsOfStudyProbeSearch(fieldsOfStudyProbeIndex(), FOS_PROBE_ROW_EXTRA))->toBe([]);
});

it('indexes the other keys of each alternate-name row when the transformer is removed', function (): void {
    // The control: the local driver flattens the raw rows itself, so the alternate names are still found,
    // and the row's other keys are indexed with them; the transformer is what keeps those out
    $handle = fieldsOfStudyProbeIndex(withTransformers: false);

    expect(fieldsOfStudyProbeSearch($handle, FOS_PROBE_ROW_EXTRA))->toBe([FOS_PROBE_SLUG])
        ->and(fieldsOfStudyProbeSearch($handle, FOS_PROBE_ALTERNATES[0]))->toBe([FOS_PROBE_SLUG]);
});
