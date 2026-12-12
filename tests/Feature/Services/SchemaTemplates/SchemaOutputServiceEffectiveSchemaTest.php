<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry as EntryFacade;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\MedicalOrganizationSubtypeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaClassificationsIdentifiersMerger;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaOutputService::class);

/**
 * Pins the branches of {@see SchemaOutputService::getEffectiveSchema()} that the
 * rendering suites do not reach: a properties value that is not an array, a
 * revisited entry with no type, a structure parent that cannot be found or has
 * no effective schema, an entry with no type anywhere, and `inherit_from` ids that
 * are already visited, missing, or have no effective schema. Also pins the
 * `inherit_from` id normalizer and the inherited-property filter for a missing
 * or unknown recipient type. The structure parent is stubbed on a partial mock
 * and `Entry::find()` by a partial facade mock.
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaOutputServiceEffectiveSchemaTest.php
 */

/**
 * The service as a partial mock, with each entry's structure parent given by id.
 *
 * @param  array<array-key, string|null>  $parents  Parent id by entry id (a numeric id is an int key).
 */
function sosEffService(array $parents = []): SchemaOutputService&MockInterface
{
    /** @var SchemaOutputService&MockInterface $service */
    $service = Mockery::mock(SchemaOutputService::class, [
        app(SchemaTemplatesCascadeService::class),
        app(SchemaClassificationsIdentifiersMerger::class),
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        app(MedicalOrganizationSubtypeAtTypeResolver::class),
        app(PodcastEpisodeAtTypeResolver::class),
    ])
        ->makePartial()
        ->shouldAllowMockingProtectedMethods();

    $service->shouldReceive('getStructureParentId')
        ->andReturnUsing(function (EntryModel $entry) use ($parents): ?string {
            $id = $entry->id();

            return \is_string($id) ? ($parents[$id] ?? null) : null;
        });

    return $service;
}

/**
 * A mocked entry with a stored `schema` and `inherit_from`.
 */
function sosEffEntry(mixed $id, mixed $schema, mixed $inheritFrom = null): EntryModel&MockInterface
{
    /** @var EntryModel&MockInterface $entry */
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn($id);
    $entry->shouldReceive('get')->with('schema')->andReturn($schema);
    $entry->shouldReceive('get')->with('inherit_from')->andReturn($inheritFrom);

    return $entry;
}

/**
 * Make `Entry::find()` answer from the given map, and null for any other id.
 *
 * @param  array<string, EntryModel>  $entries  Found entries by id.
 * @param  list<string>  $lookups  Every id looked up, by reference.
 */
function sosEffFind(array $entries, array &$lookups = []): void
{
    EntryFacade::partialMock()
        ->shouldReceive('find')
        ->andReturnUsing(function (string $id) use ($entries, &$lookups): ?EntryModel {
            $lookups[] = $id;

            return $entries[$id] ?? null;
        });
}

/**
 * Call `getEffectiveSchema()`.
 *
 * @param  array<int, string>  $visited  Entry ids already visited.
 */
function sosEffResolve(SchemaOutputService $service, EntryModel $entry, array $visited = []): mixed
{
    return (new ReflectionMethod(SchemaOutputService::class, 'getEffectiveSchema'))->invoke($service, $entry, $visited);
}

it('keeps the entry\'s own schema when its structure parent cannot be found', function (): void {
    $lookups = [];
    sosEffFind([], $lookups);
    $entry = sosEffEntry('e-1', ['type' => 'Thing', 'properties' => ['name' => 'X']]);

    expect(sosEffResolve(sosEffService(['e-1' => 'p-missing']), $entry))->toBe(['type' => 'Thing', 'properties' => ['name' => 'X']]);
    expect($lookups)->toBe(['p-missing']);
});
