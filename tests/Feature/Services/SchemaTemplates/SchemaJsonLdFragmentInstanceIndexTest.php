<?php

declare(strict_types=1);

use App\Services\SchemaTemplates\SchemaJsonLdAtIdDeduplication;
use App\Services\SchemaTemplates\SchemaJsonLdFragmentCache;
use App\Services\SchemaTemplates\SchemaJsonLdOutputCache;
use App\Services\SchemaTemplates\SchemaOutputService;
use App\Services\SchemaTemplates\SchemaTemplateEmitContext;
use App\Services\SchemaTemplates\SchemaTemplateInstanceWatermarkBag;
use App\Services\SchemaTemplates\SchemaTemplatesCascadeService;
use App\Services\SchemaTemplates\SchemaThingFromRelationshipResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Data;
use Tests\TestCase;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaOutputService::class);

/**
 * Pins how a cached JSON-LD fragment's template instance suffixes are placed in
 * a later graph build (UAMS-Web/uams-statamic#1692).
 *
 * A request stopped part way through a graph build leaves the fragments it
 * built in the cache, but no page output, so the next request composes the
 * graph again from those fragments. A fragment keeps the `<template uuid>-<n>`
 * `@id`s its own build allocated. Before the fix, serving it marked those ids
 * emitted without moving the instance watermark, so the page's own person
 * allocated the same suffixes for her occupations, found them emitted, and
 * referenced the cached person's occupations instead of her own.
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaJsonLdFragmentInstanceIndexTest.php
 */
const FRAG_IDX_OCCUPATION = 'd4f58c4f-ee5c-4536-af1c-6e3dc3f2da4f';

const FRAG_IDX_CATEGORY = '1c6113fa-0aa1-48a6-b6ba-b72205426b8b';

/**
 * The `@id` of a template instance.
 */
function fragIdxAtId(string $template, int $index): string
{
    return "https://example.test#{$template}-{$index}";
}

/**
 * A cached person with two occupations, each with a nested category, and a
 * repeat reference to the first occupation, as a live build emits them.
 *
 * @return array<string, mixed>
 */
function fragIdxCachedPerson(): array
{
    return [
        '@type' => 'Person',
        'name' => 'C. Lowry Barnes',
        'hasOccupation' => [
            ['@id' => fragIdxAtId(FRAG_IDX_OCCUPATION, 0), '@type' => 'Occupation', 'name' => 'chancellor', 'occupationalCategory' => ['@id' => fragIdxAtId(FRAG_IDX_CATEGORY, 0), '@type' => 'CategoryCode']],
            ['@id' => fragIdxAtId(FRAG_IDX_OCCUPATION, 1), '@type' => 'Occupation', 'name' => 'department chair', 'occupationalCategory' => ['@id' => fragIdxAtId(FRAG_IDX_CATEGORY, 1), '@type' => 'CategoryCode']],
        ],
        'jobTitle' => ['@id' => fragIdxAtId(FRAG_IDX_OCCUPATION, 0)],
    ];
}

/**
 * A fresh graph build's emit context, anchored on one graph slot.
 *
 * @param  array<int, string>  $graphEntryIds
 */
function fragIdxEmitContext(array $graphEntryIds = ['page-slot']): SchemaTemplateEmitContext
{
    $emittedEntryIds = [];
    $emittedNodeIds = [];
    $materialized = [];

    return new SchemaTemplateEmitContext($emittedEntryIds, $emittedNodeIds, $materialized, $graphEntryIds, null, new SchemaTemplateInstanceWatermarkBag);
}

/**
 * Reserve a fragment's suffixes against a graph's emitted ids and bag.
 *
 * @param  array<string, mixed>  $fragment
 * @param  array<string, bool>  $emittedNodeIds
 * @param  array<int, string>  $graphEntryIds
 */
function fragIdxReserve(array $fragment, SchemaTemplateInstanceWatermarkBag $bag, array $emittedNodeIds = [], array $graphEntryIds = ['page-slot']): bool
{
    return app(SchemaOutputService::class)->reserveTemplateInstanceIndexesForCachedNodeFragment($fragment, $emittedNodeIds, $graphEntryIds, $bag);
}

/**
 * The suffix the real allocator commits for a requested index under a graph.
 *
 * @param  array<int, string>  $graphEntryIds
 */
function fragIdxAllocate(SchemaOutputService $output, string $template, int $requested, SchemaTemplateInstanceWatermarkBag $bag, array $graphEntryIds = ['page-slot']): ?int
{
    $allocate = new ReflectionMethod(SchemaOutputService::class, 'resolveEffectiveTemplateInstanceIndexForWatermark');

    /** @var int|null $index */
    $index = $allocate->invoke($output, $template, null, $graphEntryIds, ['schema_template_instance_index' => $requested], $bag, true);

    return $index;
}

beforeEach(function (): void {
    Data::shouldReceive('findByRequestUrl')->andReturnNull()->byDefault();
    Cache::flush();
    Config::set('schema_templates.json_ld_cache.enabled', true);
    Config::set('schema_templates.json_ld_cache.fragments_enabled', true);
    Config::set('schema_templates.json_ld_compose_profile.enabled', false);
});

it('gives the page person her own occupations when the graph is composed again from a stopped request\'s fragments', function (): void {
    // A schema output service whose reserve, replay and allocation are real, and
    // whose one standalone build returns the cached person
    /** @var SchemaOutputService&MockInterface $output */
    $output = Mockery::mock(SchemaOutputService::class)->makePartial();
    $output->shouldReceive('buildFlattenedSchemaAntlersContextFromDataObject')->andReturn([]);
    $output->shouldReceive('buildStandaloneSchemaObjectNodeSharingEmittedNodeIds')->once()->andReturnUsing(
        function (string $template, mixed $entity, array $context, array &$emittedNodeIds, array &$materialized, ?array $graph, SchemaTemplateInstanceWatermarkBag $bag) use ($output): array {
            // The live build allocates its suffixes from the graph's bag
            fragIdxAllocate($output, FRAG_IDX_OCCUPATION, 0, $bag);
            fragIdxAllocate($output, FRAG_IDX_OCCUPATION, 1, $bag);
            fragIdxAllocate($output, FRAG_IDX_CATEGORY, 0, $bag);
            fragIdxAllocate($output, FRAG_IDX_CATEGORY, 1, $bag);

            return fragIdxCachedPerson();
        }
    );

    $cascade = Mockery::mock(SchemaTemplatesCascadeService::class);
    $resolver = new SchemaThingFromRelationshipResolver($output, $cascade, new SchemaJsonLdAtIdDeduplication, new SchemaJsonLdFragmentCache(new SchemaJsonLdOutputCache));

    $founder = Mockery::mock(EntryModel::class);
    $founder->shouldReceive('id')->andReturn('c-lowry-barnes');
    $founder->shouldReceive('absoluteUrl')->andReturn('https://example.test/people/c-lowry-barnes');
    $founder->shouldReceive('url')->andReturnNull();
    $founder->shouldReceive('collectionHandle')->andReturn('people');
    $founder->shouldReceive('site')->andReturnNull();
    $founder->shouldReceive('slug')->andReturn('c-lowry-barnes');
    $resolveFounder = fn (SchemaTemplateEmitContext $emit): string => $resolver->resolve(['founder' => [$founder]], [
        'current_field' => 'founder',
        'schema_object' => 'person-template',
        'merge_source_context' => 'false',
        'global_handle' => 'settings',
        'emit_context' => $emit,
    ]);

    // The stopped request: its graph build caches the founder fragment, and the
    // request ends before any page output is written
    $resolveFounder(fragIdxEmitContext());

    // The next request composes the graph again, serving the founder from the cache
    $emit = fragIdxEmitContext();
    $resolveFounder($emit);

    // The page person's own two occupations, allocated after the founder's
    $own = [
        fragIdxAllocate($output, FRAG_IDX_OCCUPATION, 0, $emit->templateInstanceWatermarkBag),
        fragIdxAllocate($output, FRAG_IDX_OCCUPATION, 1, $emit->templateInstanceWatermarkBag),
    ];

    // Her suffixes follow the founder's, so neither names an emitted node
    expect($emit->emittedNodeIds)->toHaveKeys([fragIdxAtId(FRAG_IDX_OCCUPATION, 0), fragIdxAtId(FRAG_IDX_OCCUPATION, 1)])
        ->and($own)->toBe([2, 3])
        ->and($emit->emittedNodeIds)->not->toHaveKey(fragIdxAtId(FRAG_IDX_OCCUPATION, 2))
        ->and($emit->emittedNodeIds)->not->toHaveKey(fragIdxAtId(FRAG_IDX_OCCUPATION, 3));
});

it('reserves each template past the highest suffix the fragment holds', function (): void {
    $bag = new SchemaTemplateInstanceWatermarkBag;
    $output = app(SchemaOutputService::class);

    expect(fragIdxReserve(fragIdxCachedPerson(), $bag))->toBeTrue()
        ->and(fragIdxAllocate($output, FRAG_IDX_OCCUPATION, 0, $bag))->toBe(2)
        ->and(fragIdxAllocate($output, FRAG_IDX_CATEGORY, 0, $bag))->toBe(2);
});

it('keeps a watermark the graph already moved further', function (): void {
    $bag = new SchemaTemplateInstanceWatermarkBag;
    $output = app(SchemaOutputService::class);
    // The graph already issued suffixes 0 to 6 of the occupation template
    fragIdxAllocate($output, FRAG_IDX_OCCUPATION, 6, $bag);

    // A fragment carrying higher suffixes than the graph has issued
    $fragment = ['@type' => 'Person', 'hasOccupation' => [['@id' => fragIdxAtId(FRAG_IDX_OCCUPATION, 4), '@type' => 'Occupation']]];

    expect(fragIdxReserve($fragment, $bag))->toBeTrue()
        ->and(fragIdxAllocate($output, FRAG_IDX_OCCUPATION, 0, $bag))->toBe(7);
});

it('reserves under the graph anchor that live allocations share', function (): void {
    $bag = new SchemaTemplateInstanceWatermarkBag;
    $output = app(SchemaOutputService::class);

    fragIdxReserve(fragIdxCachedPerson(), $bag, [], ['', 'page-slot']);

    // The first non-empty slot anchors both; a different graph is untouched
    expect(fragIdxAllocate($output, FRAG_IDX_OCCUPATION, 0, $bag, ['', 'page-slot']))->toBe(2)
        ->and(fragIdxAllocate($output, FRAG_IDX_OCCUPATION, 0, $bag, ['other-slot']))->toBe(0);
});

it('accepts a fragment without suffixed ids and reserves nothing', function (array $graphEntryIds): void {
    /** @var array<int, string> $graphEntryIds */
    $bag = new SchemaTemplateInstanceWatermarkBag;
    $fragment = ['@type' => 'Person', '@id' => 'https://example.test#'.FRAG_IDX_OCCUPATION, 'sameAs' => ['@id' => 'https://example.test/x']];

    expect(fragIdxReserve($fragment, $bag, [], $graphEntryIds))->toBeTrue()
        ->and($bag->lastIssuedByKey)->toBe([]);
})->with([
    'anchored graph' => [['page-slot']],
    'graph without an anchor' => [[]],
]);

it('refuses a fragment whose suffixes cannot be placed, reserving nothing', function (Closure $case): void {
    /** @var array{0: array<string, mixed>, 1: array<string, bool>, 2: array<int, string>} $args */
    $args = $case();
    [$fragment, $emittedNodeIds, $graphEntryIds] = $args;
    $bag = new SchemaTemplateInstanceWatermarkBag;

    expect(fragIdxReserve($fragment, $bag, $emittedNodeIds, $graphEntryIds))->toBeFalse()
        ->and($bag->lastIssuedByKey)->toBe([]);
})->with([
    // The graph already emitted a different node under one of the fragment's ids
    'suffix already emitted' => [fn (): array => [fragIdxCachedPerson(), [fragIdxAtId(FRAG_IDX_CATEGORY, 1) => true], ['page-slot']]],
    // The fragment references a node of the build that cached it
    'reference to a node it does not carry' => [fn (): array => [['@type' => 'Person', 'hasOccupation' => [['@id' => fragIdxAtId(FRAG_IDX_OCCUPATION, 3)]]], [], ['page-slot']]],
    // Live allocations anchor on their own context entities, which a fragment cannot name
    'graph without an anchor' => [fn (): array => [fragIdxCachedPerson(), [], ['', '']]],
]);
