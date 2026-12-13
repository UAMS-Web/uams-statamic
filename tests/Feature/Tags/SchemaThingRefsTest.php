<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Entries\EntryCollection;
use Statamic\Facades\Antlers;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Tags\Parameters;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Tags\SchemaThingRefs;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaThingRefsResolver;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * Unit tests for the `schema_thing_refs` Antlers tag and
 * `SchemaThingRefsResolver` JSON-LD @id output.
 *
 * Mutation: 100% on UAMSWeb\Aether\Schema\Tags\SchemaThingRefs (35 mutants, --covered-only; every line covered).
 *
 * @command  php artisan test --compact tests/Feature/Tags/SchemaThingRefsTest.php
 */

/**
 * Synthetic schema_objects entry id used with mocked `Entry::whereInId` (no
 * content dependency).
 */
const SCHEMA_THING_REFS_MOCK_SCHEMA_OBJECT_ENTRY_ID = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

/**
 * A linked place entry whose entries field holds the given schema_objects ids.
 *
 * @param  string  $field  The linked entry's entries field handle
 * @param  list<string>  $schemaObjectIds  The ids that field stores
 * @return EntryModel&MockInterface The place stand-in
 */
function schemaThingRefsLinkedPlace(string $field, array $schemaObjectIds): EntryModel
{
    /** @var EntryModel&MockInterface $place */
    $place = Mockery::mock(EntryModel::class);
    $place->shouldReceive('value')->with($field)->andReturn($schemaObjectIds);

    return $place;
}

/**
 * Stub the schema_objects entry load and its canonical @id for one id.
 *
 * @param  string  $schemaObjectId  The schema_objects entry id
 */
function schemaThingRefsStubSchemaObject(string $schemaObjectId): void
{
    /** @var EntryModel&MockInterface $schemaObject */
    $schemaObject = Mockery::mock(EntryModel::class);
    $schemaObject->shouldReceive('id')->andReturn($schemaObjectId);
    $schemaObject->shouldReceive('collectionHandle')->andReturn('schema_objects');

    EntryFacade::shouldReceive('whereInId')
        ->once()
        ->with([$schemaObjectId])
        ->andReturn(EntryCollection::make([$schemaObject]));

    $schemaOutputService = Mockery::mock(SchemaOutputService::class);
    $schemaOutputService->shouldReceive('getCanonicalAtIdForSchemaEntry')
        ->once()
        ->with($schemaObject)
        ->andReturn('https://example.test/#'.$schemaObjectId);
    app()->instance(SchemaOutputService::class, $schemaOutputService);
}

it('linked entries mode reads each linked entry\'s schema object (#2597)', function () {
    EntryFacade::shouldReceive('find')
        ->once()
        ->with('place-id')
        ->andReturn(schemaThingRefsLinkedPlace('schema_object', [SCHEMA_THING_REFS_MOCK_SCHEMA_OBJECT_ENTRY_ID]));

    schemaThingRefsStubSchemaObject(SCHEMA_THING_REFS_MOCK_SCHEMA_OBJECT_ENTRY_ID);

    $output = Antlers::parse(
        '{{ schema_thing_refs mode="linked_entries" field="geographic_location" }}',
        ['geographic_location' => ['place-id']],
        true
    );

    $decoded = json_decode((string) $output, true);

    expect(data_get($decoded, '0.@id'))->toBe('https://example.test/#'.SCHEMA_THING_REFS_MOCK_SCHEMA_OBJECT_ENTRY_ID);
});

/**
 * Bind a resolver double, returning it so a test can set expectations on it.
 *
 * @return SchemaThingRefsResolver&MockInterface
 */
function schemaThingRefsResolverDouble(): SchemaThingRefsResolver
{
    /** @var SchemaThingRefsResolver&MockInterface $resolver */
    $resolver = Mockery::mock(SchemaThingRefsResolver::class);
    app()->instance(SchemaThingRefsResolver::class, $resolver);

    return $resolver;
}

/**
 * Run the tag with the given parameters and context.
 *
 * @param  array<mixed>  $parameters
 * @param  array<mixed>  $context
 */
function schemaThingRefsTag(array $parameters, array $context = []): string
{
    $tag = new SchemaThingRefs;
    $tag->setContext($context);
    $tag->setParameters($parameters);

    return $tag->index();
}
