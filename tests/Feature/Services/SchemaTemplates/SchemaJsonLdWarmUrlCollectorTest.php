<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Contracts\Globals\GlobalSet as GlobalSetContract;
use Statamic\Contracts\Globals\Variables as GlobalVariablesContract;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Term as TermFacade;
use Statamic\Sites\Site as StatamicSite;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdWarmUrlCollector;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * @covers \UAMSWeb\Aether\Schema\Templates\SchemaJsonLdWarmUrlCollector
 *
 * Mutation: not recorded. An earlier figure here (100% on UAMSWeb\Aether\Schema\Templates\SchemaJsonLdWarmUrlCollector,
 * 252 mutants, --covered-only) named no command or revision and was removed (UAMS-Web/uams-statamic-archive#2915).
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaJsonLdWarmUrlCollectorTest.php
 */

/**
 * Base warm config slice shared across the collector scenarios.
 *
 * @return array<string, mixed>
 */
function schemaJsonLdWarmUrlCollectorBaseSlice(): array
{
    return [
        'global_fallback_site_handle' => null,
        'global_entry_fields_by_collection' => [],
        'global_taxonomy_entry_traversals' => [],
        'homepage_collection_handle' => 'pages',
        'homepage_uri_candidates' => ['/'],
    ];
}

/**
 * A published `pages` home entry whose absoluteUrl is the given value.
 *
 * @return EntryModel&MockInterface
 */
function schemaJsonLdWarmUrlCollectorMockHomeEntry(
    string $absoluteUrl
): EntryModel {
    $collection = Mockery::mock();
    $collection->shouldReceive('handle')->andReturn('pages');

    /** @var EntryModel&MockInterface $entry */
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('published')->andReturn(true);
    $entry->shouldReceive('collection')->andReturn($collection);
    $entry->shouldReceive('absoluteUrl')->andReturn($absoluteUrl);

    return $entry;
}

/**
 * A site that answers only its handle.
 */
function warmSite(string $handle): StatamicSite
{
    $site = Mockery::mock(StatamicSite::class);
    $site->shouldReceive('handle')->andReturn($handle);

    return $site;
}

/**
 * An entry with the given publish state, absolute URL and collection handle.
 */
function warmEntry(bool $published = true, mixed $url = null, ?string $collection = 'pages'): EntryModel
{
    $handle = $collection === null ? null : tap(Mockery::mock(), fn ($mock) => $mock->shouldReceive('handle')->andReturn($collection));

    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('published')->andReturn($published);
    $entry->shouldReceive('isRedirect')->andReturnFalse();
    $entry->shouldReceive('collection')->andReturn($handle);
    $entry->shouldReceive('absoluteUrl')->andReturn($url);

    return $entry;
}

/**
 * Global variables answering from the given data.
 *
 * @param  array<string, mixed>  $data
 */
function warmVariables(array $data): GlobalVariablesContract
{
    $variables = Mockery::mock(GlobalVariablesContract::class);
    $variables->shouldReceive('get')->andReturnUsing(fn (string $field): mixed => $data[$field] ?? null);

    return $variables;
}

/**
 * Serve entries by uri and id, global sets by handle (each a map of site handle to
 * variables), and terms by full id or by taxonomy and slug.
 *
 * @param  array<string, EntryModel>  $byUri
 * @param  array<string, EntryModel>  $byId
 * @param  array<string, array<array-key, mixed>>  $globalSets  Global set handle to site handle to variables
 * @param  array<string, mixed>  $termsById
 * @param  array<string, mixed>  $termsBySlug  Keyed "taxonomy/slug"
 * @param  ArrayObject<int, string>|null  $setLookups  Records each global set handle looked up
 */
function warmServe(array $byUri = [], array $byId = [], array $globalSets = [], array $termsById = [], array $termsBySlug = [], ?ArrayObject $setLookups = null): void
{
    EntryFacade::shouldReceive('findByUri')->andReturnUsing(fn (string $uri): ?EntryModel => $byUri[$uri] ?? null);
    EntryFacade::shouldReceive('find')->andReturnUsing(fn (string $id): ?EntryModel => $byId[$id] ?? null);

    GlobalSet::shouldReceive('findByHandle')->andReturnUsing(function (string $handle) use ($globalSets, $setLookups): ?GlobalSetContract {
        $setLookups?->append($handle);

        if (! array_key_exists($handle, $globalSets)) {
            return null;
        }

        $set = Mockery::mock(GlobalSetContract::class);
        $set->shouldReceive('in')->andReturnUsing(function (string $site) use ($globalSets, $handle): ?GlobalVariablesContract {
            $variables = $globalSets[$handle][$site] ?? null;

            return $variables instanceof GlobalVariablesContract ? $variables : null;
        });

        return $set;
    });

    TermFacade::shouldReceive('find')->andReturnUsing(fn (string $id): mixed => $termsById[$id] ?? null);
    TermFacade::shouldReceive('query')->andReturnUsing(function () use ($termsBySlug) {
        $where = [];
        $query = Mockery::mock();
        $query->shouldReceive('where')->andReturnUsing(function (string $column, string $value) use (&$where, $query) {
            $where[$column] = $value;

            return $query;
        });
        $query->shouldReceive('first')->andReturnUsing(function () use (&$where, $termsBySlug): mixed {
            return $termsBySlug[($where['taxonomy'] ?? '').'/'.($where['slug'] ?? '')] ?? null;
        });

        return $query;
    });

    Site::shouldReceive('default')->andReturn(warmSite('default'));
}

/**
 * A term with the given id whose fields answer from the given data.
 *
 * @param  array<string, mixed>  $data
 */
function warmTerm(mixed $id, array $data): LocalizedTerm
{
    $term = Mockery::mock(LocalizedTerm::class);
    $term->shouldReceive('id')->andReturn($id);
    $term->shouldReceive('get')->andReturnUsing(fn (string $field): mixed => $data[$field] ?? null);

    return $term;
}

/**
 * A taxonomy-level term (not localized) with the given id whose fields answer from the given data.
 *
 * @param  array<string, mixed>  $data
 */
function warmPlainTerm(string $id, array $data): Term
{
    $term = Mockery::mock(Term::class);
    $term->shouldReceive('id')->andReturn($id);
    $term->shouldReceive('get')->andReturnUsing(fn (string $field): mixed => $data[$field] ?? null);

    return $term;
}

/**
 * Collect for the given site with the given slice over the base one.
 *
 * @param  array<array-key, mixed>  $slice
 * @return array{urls: list<string>, people_entry_ids: list<string>, schema_object_entry_ids: list<string>, warnings: list<string>, globals_site_handle_used: string|null, homepage_uri: string|null, globals_localization_site_by_global_set: array<string, string|null>}
 */
function warmCollect(array $slice, string $site = 'default'): array
{
    /** @var array<string, mixed> $merged */
    $merged = [...schemaJsonLdWarmUrlCollectorBaseSlice(), ...$slice];

    return (new SchemaJsonLdWarmUrlCollector($merged))->collectForSite(warmSite($site));
}

it('follows global terms to their entries, by slug or by full id, inferring each entry\'s collection', function () {
    warmServe(
        byId: [
            'person-1' => warmEntry(url: 'https://example.test/people/one', collection: 'people'),
            'page-1' => warmEntry(url: 'https://example.test/page', collection: 'pages'),
            'object-1' => warmEntry(url: 'https://example.test/object', collection: 'schema_objects'),
            'orphan-1' => warmEntry(url: 'https://example.test/orphan', collection: null),
        ],
        globalSets: ['settings' => ['default' => warmVariables([
            'groups' => ['full', '', 3, 'groups::other', 'gone', 'groups::gone'],
            'single' => 'odd',
            'number' => 12,
            'blank' => '',
            'plain' => ['groups::plain', 'plain-slug'],
        ])]],
        termsById: [
            'groups::other' => warmTerm('groups::other', ['members' => 'page-1']),
            'groups::plain' => warmPlainTerm('groups::plain', ['members' => ['object-1']]),
        ],
        termsBySlug: [
            'groups/full' => warmTerm('groups::full', ['members' => ['person-1', 'object-1', 'orphan-1', 'unknown-1']]),
            'groups/odd' => warmTerm(['not', 'scalar'], ['members' => ['missing-entry']]),
            'groups/plain-slug' => warmPlainTerm('groups::plain-slug', ['members' => ['person-1']]),
        ],
    );

    $result = warmCollect(['global_taxonomy_entry_traversals' => [[
        // A missing set ahead of the rest, so the walk must pass over it and go on
        'global_set_field_handles' => ['absent.groups', 'settings.groups', 'no-dot', 'settings.single', 'settings.number', 'settings.blank', 'settings.plain'],
        'taxonomy_handle' => 'groups',
        'term_entries_field' => 'members',
        'term_entries_field_collection_handle' => '',
    ]]]);

    expect($result['urls'])->toBe(['https://example.test/people/one', 'https://example.test/page'])
        ->and($result['people_entry_ids'])->toBe(['person-1'])
        ->and($result['schema_object_entry_ids'])->toBe(['object-1'])
        ->and(array_values(array_filter($result['warnings'], fn (string $w): bool => ! str_starts_with($w, 'No published homepage'))))->toBe([
            'Global set absent was not found.',
            'Could not determine entry collection for id orphan-1 (term groups::full); set term_entries_field_collection_handle on the rule.',
            'Could not determine entry collection for id unknown-1 (term groups::full); set term_entries_field_collection_handle on the rule.',
            'Could not resolve term "gone" for taxonomy groups (settings.groups).',
            'Could not resolve term "groups::gone" for taxonomy groups (settings.groups).',
            'Invalid global field reference "no-dot" in taxonomy traversal rule.',
            'Could not determine entry collection for id missing-entry (term ); set term_entries_field_collection_handle on the rule.',
        ]);
});

it('files a traversal\'s entries under the rule\'s collection when it names one', function (string $collection, array $people, array $objects, array $urls) {
    warmServe(
        byId: ['entry-1' => warmEntry(url: 'https://example.test/entry', collection: 'pages')],
        globalSets: ['settings' => ['default' => warmVariables(['groups' => 'full'])]],
        termsBySlug: ['groups/full' => warmTerm('groups::full', ['members' => ['entry-1']])],
    );

    $result = warmCollect(['global_taxonomy_entry_traversals' => [[
        'global_set_field_handles' => ['settings.groups'],
        'taxonomy_handle' => 'groups',
        'term_entries_field' => 'members',
        'term_entries_field_collection_handle' => $collection,
    ]]]);

    expect($result['people_entry_ids'])->toBe($people)
        ->and($result['schema_object_entry_ids'])->toBe($objects)
        ->and($result['urls'])->toBe($urls);
})->with([
    'people' => ['people', ['entry-1'], [], ['https://example.test/entry']],
    'schema objects' => ['schema_objects', [], ['entry-1'], []],
]);
