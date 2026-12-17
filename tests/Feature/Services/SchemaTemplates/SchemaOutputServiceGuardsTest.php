<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Fields\Field;
use Statamic\Fields\Value;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\MedicalOrganizationSubtypeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaClassificationsIdentifiersMerger;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\EffectiveSchemaResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\PropertyValueResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\SchemaOutputCollaborators;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateNodeBuildStack;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * Pins the guard branches of {@see SchemaOutputService} that the rendering suites
 * do not reach: early returns for empty, missing, skipped or unparseable input in
 * the type override, property value, `@id` suffix, template instance index,
 * terms-like field, overlay slug and memo helpers, and in
 * `schemaObjectEntryToNode()` and `buildStandaloneSchemaObjectNodeSharingEmittedNodeIds()`.
 * Collaborators are stubbed on a partial mock and `Entry::find()` by a partial
 * facade mock, so each guard is asserted on its own. Since `uams-web/aether-schema`
 * v0.4.0 the service delegates to collaborator classes, so a stub on a method that
 * moved goes on a partial mock of its collaborator, wired in by
 * {@see sosGuardStubCollaborators()} (#2113).
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaOutputServiceGuardsTest.php
 */

/**
 * The service as a partial mock.
 */
function sosGuardService(): SchemaOutputService&MockInterface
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

    return $service;
}

/**
 * Call a non-public method of the service.
 */
function sosGuardCall(SchemaOutputService $service, string $method, mixed ...$args): mixed
{
    return schemaMethodCall($service, $method, ...$args);
}

/**
 * Replace the named collaborators of the service with partial mocks of themselves.
 *
 * Builds the service's collaborator bag through {@see SchemaOutputCollaborators::make()},
 * whose `$decorate` hook swaps each named class for a partial mock built on the same
 * constructor arguments, so every collaborator that holds one holds the mock. The
 * node closures come from the service object, so a stub on the service's own
 * `entryIdToNodeId()` still applies.
 *
 * @template T of object
 *
 * @param  list<class-string<T>>  $classes  The collaborator classes to mock.
 * @return array<class-string<T>, T&MockInterface>
 */
function sosGuardStubCollaborators(SchemaOutputService $service, array $classes): array
{
    $mocks = [];
    $read = fn (string $property): mixed => (new ReflectionProperty(SchemaOutputService::class, $property))->getValue($service);

    $parts = SchemaOutputCollaborators::make(
        mustBe(SchemaJsonLdAtIdDeduplication::class, $read('jsonLdAtIdDeduplication'), 'the deduplication service'),
        mustBe(SchemaJsonLdSchemaObjectEmissionCoordinator::class, $read('schemaObjectEmissionCoordinator'), 'the emission coordinator'),
        mustBe(JsonLdCompositionProfiler::class, $read('jsonLdCompositionProfiler'), 'the composition profiler'),
        (new ReflectionMethod($service, 'schemaObjectEntryToNode'))->getClosure($service),
        (new ReflectionMethod($service, 'entryIdToNodeId'))->getClosure($service),
        function (object $collaborator) use ($classes, &$mocks): object {
            if (! in_array($collaborator::class, $classes, true)) {
                return $collaborator;
            }

            $arguments = [];
            foreach ((new ReflectionClass($collaborator))->getConstructor()?->getParameters() ?? [] as $parameter) {
                $arguments[] = (new ReflectionProperty($collaborator, $parameter->getName()))->getValue($collaborator);
            }

            $mock = Mockery::mock($collaborator::class, $arguments)->makePartial()->shouldAllowMockingProtectedMethods();
            $mocks[$collaborator::class] = $mock;

            return $mock;
        },
    );

    (new ReflectionProperty(SchemaOutputService::class, 'collaborators'))->setValue($service, $parts);

    /** @var array<class-string<T>, T&MockInterface> $mocks */
    return $mocks;
}

/**
 * Call `resolvePropertyValue()` with no context entity.
 */
function sosGuardResolveProperty(SchemaOutputService $service, mixed $value): mixed
{
    $emittedEntryIds = [];
    $emittedNodeIds = [];
    $materialized = [];

    $owner = schemaMethodOwner($service, 'resolvePropertyValue');

    return (new ReflectionMethod($owner, 'resolvePropertyValue'))->invokeArgs($owner, [
        $value,
        null,
        [],
        [],
        &$emittedEntryIds,
        &$emittedNodeIds,
        &$materialized,
        [],
        null,
    ]);
}

/**
 * Call `schemaObjectEntryToNode()` with no context entity.
 *
 * @param  array<int, string>  $visitedIds  Entry ids being built.
 */
function sosGuardEntryToNode(SchemaOutputService $service, string $entryId, array $visitedIds = []): mixed
{
    $emittedEntryIds = [];
    $emittedNodeIds = [];
    $materialized = [];

    return (new ReflectionMethod(SchemaOutputService::class, 'schemaObjectEntryToNode'))->invokeArgs($service, [
        $entryId,
        null,
        [],
        $visitedIds,
        &$emittedEntryIds,
        &$emittedNodeIds,
        &$materialized,
        [],
        null,
        null,
    ]);
}

/**
 * A blueprint field mock with a handle and a `max_items` setting.
 */
function sosGuardField(string $handle, mixed $maxItems): Field&MockInterface
{
    /** @var Field&MockInterface $field */
    $field = Mockery::mock(Field::class);
    $field->shouldReceive('handle')->andReturn($handle);
    $field->shouldReceive('get')->with('max_items')->andReturn($maxItems);
    $field->shouldReceive('get')->with('taxonomies')->andReturn([]);

    return $field;
}

it('finds a type override compatible only through a known type\'s ancestors', function (array $override, array $entry, bool $expected): void {
    expect(sosGuardCall(sosGuardService(), 'typeOverrideListIsCompatibleWithEntryTypes', $override, $entry))->toBe($expected);
})->with([
    'the same name' => [['Thing'], ['Thing'], true],
    'an unknown override' => [['NotARealSchemaOrgType'], ['Thing'], false],
    'a subtype of the entry type' => [['Person'], ['Thing'], true],
    'an unrelated known type' => [['Person'], ['Place'], false],
    'an unknown override equal to a later entry type' => [['NotARealSchemaOrgType'], ['Thing', 'NotARealSchemaOrgType'], true],
])->coversNothing();

it('decides whether a group\'s custom rows are set', function (mixed $value, bool $expected): void {
    expect(sosGuardCall(sosGuardService(), 'propertyValueRowsNonEmpty', $value))->toBe($expected);
})->with([
    'null' => [null, false],
    'an empty string' => ['', false],
    'an empty list' => [[], false],
    'rows' => [[['type' => 'text']], true],
    'a legacy string' => ['legacy', true],
])->coversNothing();

/**
 * The service with each replicator row resolving to its own `out` value.
 */
function sosGuardRowsService(): SchemaOutputService&MockInterface
{
    $service = sosGuardService();
    sosGuardStubCollaborators($service, [PropertyValueResolver::class])[PropertyValueResolver::class]
        ->shouldReceive('resolveSingleReplicatorRowToValue')->andReturnUsing(fn (array $row): mixed => $row['out'] ?? null);

    return $service;
}

/**
 * The service building `tpl-1` from the given type and properties, recording every
 * property resolution and node id computed.
 *
 * @param  array<string, mixed>  $properties
 * @param  list<array<string, mixed>>  $resolutions  Each property resolution, by reference.
 * @param  list<array<int, string>>  $nodeIdVisits  The visited ids each node id saw, by reference.
 */
function sosGuardNodeService(mixed $type, array $properties, array &$resolutions = [], array &$nodeIdVisits = []): SchemaOutputService&MockInterface
{
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('get')->andReturnNull();
    $entry->shouldReceive('id')->andReturn('tpl-1');
    EntryFacade::partialMock()->shouldReceive('find')->andReturn($entry);
    $service = sosGuardService();
    $service->shouldReceive('entryIdToNodeId')->andReturnUsing(function (string $id, mixed $entity, array $graph, array $visited) use (&$nodeIdVisits): string {
        $nodeIdVisits[] = $visited;

        return 'https://example.test/#'.$id;
    });
    $collaborators = sosGuardStubCollaborators($service, [EffectiveSchemaResolver::class, PropertyValueResolver::class]);
    $collaborators[EffectiveSchemaResolver::class]->shouldReceive('getEffectiveSchema')->andReturn(['type' => $type, 'properties' => $properties]);
    $collaborators[PropertyValueResolver::class]->shouldReceive('resolvePropertyValue')->andReturnUsing(
        function (mixed $value, mixed $entity, array $graph, array $visited, array &$a, array &$b, array &$c, array $context) use (&$resolutions): mixed {
            $resolutions[] = ['value' => $value, 'visited' => $visited, 'context' => $context, 'building' => SchemaTemplateNodeBuildStack::contains('tpl-1')];

            return $value;
        }
    );

    return $service;
}

/**
 * Build `tpl-1` as a node.
 *
 * @param  array<int, string>  $visited
 * @param  array<string, mixed>  $antlers
 */
function sosGuardBuildNode(SchemaOutputService $service, mixed $context = null, array $visited = [], array $antlers = [], ?SchemaTemplateInstanceWatermarkBag $bag = null, ?string $ownBusinessId = null, string $entryId = 'tpl-1'): mixed
{
    $emittedEntryIds = [];
    $emittedNodeIds = [];
    $materialized = [];

    return (new ReflectionMethod(SchemaOutputService::class, 'schemaObjectEntryToNode'))->invokeArgs($service, [
        $entryId, $context, [], $visited, &$emittedEntryIds, &$emittedNodeIds, &$materialized, $antlers, $bag, $ownBusinessId,
    ]);
}

it('types the context entity\'s own business node by its subtype, else as a podcast episode', function (?array $subtype, ?array $podcast, mixed $expected): void {
    $service = sosGuardNodeService('MedicalOrganization', []);
    $service->shouldReceive('resolveContextEntitySubtypeAtType')->once()->andReturn($subtype);
    $service->shouldReceive('resolvePodcastEpisodeAtType')->times($subtype === null ? 1 : 0)->andReturn($podcast);

    $node = mustBeArray(sosGuardBuildNode($service, null, [], [], null, 'tpl-1'), 'the built node');

    expect($node['@type'])->toBe($expected);
})->with([
    'a subtype' => [['MedicalClinic'], null, 'MedicalClinic'],
    'a podcast episode' => [null, ['Article', 'PodcastEpisode'], ['Article', 'PodcastEpisode']],
    'neither' => [null, null, 'MedicalOrganization'],
])->coversNothing();

it('keeps the declared type for a node that is not the context entity\'s own business node', function (?string $ownBusinessId): void {
    $service = sosGuardNodeService('MedicalOrganization', []);
    $service->shouldNotReceive('resolveContextEntitySubtypeAtType');
    $service->shouldNotReceive('resolvePodcastEpisodeAtType');

    $node = mustBeArray(sosGuardBuildNode($service, null, [], [], null, $ownBusinessId), 'the built node');

    expect($node['@type'])->toBe('MedicalOrganization');
})->with([
    'no own business node' => [null],
    'another entry' => ['tpl-2'],
])->coversNothing();

/**
 * The service as a partial mock over the given cascade, recording each node build.
 *
 * @param  list<array<string, mixed>>  $builds  Each node build's arguments, by reference.
 */
function sosGuardStandaloneService(SchemaTemplatesCascadeService $cascade, array &$builds): SchemaOutputService&MockInterface
{
    /** @var SchemaOutputService&MockInterface $service */
    $service = Mockery::mock(SchemaOutputService::class, [
        $cascade,
        app(SchemaClassificationsIdentifiersMerger::class),
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        app(MedicalOrganizationSubtypeAtTypeResolver::class),
        app(PodcastEpisodeAtTypeResolver::class),
    ])
        ->makePartial()
        ->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('schemaObjectEntryToNode')->andReturnUsing(
        function (string $id, mixed $entity, array $graph, array $visited, array &$a, array &$b, array &$c, array $antlers, mixed $bag, ?string $own) use (&$builds): array {
            $builds[] = ['graph' => $graph, 'bag' => $bag, 'own' => $own];

            return ['@id' => '#'.$id, '@type' => 'Thing'];
        }
    );

    return $service;
}

it('builds a standalone node against the context entity\'s cascade slots and own business node', function (): void {
    $entity = Mockery::mock(EntryModel::class);
    /** @var SchemaTemplatesCascadeService&MockInterface $cascade */
    $cascade = Mockery::mock(SchemaTemplatesCascadeService::class);
    $cascade->shouldReceive('resolve')->once()->with($entity)->andReturn(['subject_entry' => 's1', 'main_content_entry' => 'm1']);
    $builds = [];

    sosGuardStandaloneService($cascade, $builds)->buildStandaloneSchemaObjectNode('tpl-1', $entity);

    expect($builds[0]['graph'])->toBe(['s1', 'm1'])
        ->and($builds[0]['own'])->toBe('m1');
})->coversNothing();
