<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Data;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\MedicalOrganizationSubtypeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaClassificationsIdentifiersMerger;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdFragmentCache;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContext;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;
use UAMSWeb\Aether\Schema\Templates\SchemaThingFromRelationshipResolver;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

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
    /** @var int|null $index */
    $index = schemaMethodCall($output, 'resolveEffectiveTemplateInstanceIndexForWatermark', $template, null, $graphEntryIds, ['schema_template_instance_index' => $requested], $bag, true);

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
    // whose one standalone build returns the cached person. Constructed, because since
    // `uams-web/aether-schema` v0.4.0 the allocation runs on collaborators built from
    // the constructor's services (#2113)
    /** @var SchemaOutputService&MockInterface $output */
    $output = Mockery::mock(SchemaOutputService::class, [
        app(SchemaTemplatesCascadeService::class),
        app(SchemaClassificationsIdentifiersMerger::class),
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        app(MedicalOrganizationSubtypeAtTypeResolver::class),
        app(PodcastEpisodeAtTypeResolver::class),
    ])->makePartial();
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
})->coversNothing();
