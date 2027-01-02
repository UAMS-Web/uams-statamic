<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Contracts\Query\Builder as StatamicQueryBuilderContract;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Value;
use Statamic\Taxonomies\LocalizedTerm;
use Tests\Support\ContentSubmodule;
use Tests\Support\Doubles\SchemaOutputServiceTitledTerm;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * Unit tests for SchemaOutputService (effective schema inheritance).
 *
 * Mutation: not recorded. An earlier figure here (100% on UAMSWeb\Aether\Schema\Templates\SchemaOutputService,
 * 1150 mutants, --covered-only) named no command or revision and was removed (UAMS-Web/uams-statamic-archive#2915).
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaOutputServiceTest.php
 */

/**
 * Invoke the protected resolvePropertyValue method with emitter arrays by reference.
 *
 * @param  array<int, string>  $graphEntryIds  Entry ids already in the JSON-LD graph
 * @param  array<int, string>  $visitedIds  Entry ids currently visited while building nodes
 * @param  array<int, string>  $emittedEntryIds  Entry ids that already received full nodes (by reference)
 * @param  array<string, bool>  $emittedNodeIds  Node @id values already emitted (by reference)
 * @param  array<string, bool>  $materializedFullNodeAtIds  Full nodes known after shared dedupe (by reference)
 * @param  array<string, mixed>  $antlersContext  Extra variables merged into Antlers scope
 * @return mixed Resolved fragment suitable for JSON-LD output (reflection-typed)
 */
function schemaOutputServiceInvokeResolvePropertyValue(
    SchemaOutputService $service,
    mixed $value,
    mixed $contextEntity,
    array $graphEntryIds,
    array $visitedIds,
    array &$emittedEntryIds,
    array &$emittedNodeIds,
    array &$materializedFullNodeAtIds,
    array $antlersContext
): mixed {
    // Obtain the protected resolvePropertyValue method via reflection
    $method = (new ReflectionClass($service))->getMethod('resolvePropertyValue');

    // Invoke resolvePropertyValue with emitter arrays passed by reference
    return $method->invokeArgs(
        $service,
        [
            $value,
            $contextEntity,
            $graphEntryIds,
            $visitedIds,
            &$emittedEntryIds,
            &$emittedNodeIds,
            &$materializedFullNodeAtIds,
            $antlersContext,
            null,
        ]
    );
}

/**
 * Invoke the protected getEffectiveSchema method on the service.
 *
 * @param  array<int, string>  $visitedIds  Entry ids already visited (cycle detection)
 * @return mixed Effective type and properties array, or null when invalid (reflection-typed)
 */
function schemaOutputServiceInvokeGetEffectiveSchema(
    SchemaOutputService $service,
    EntryModel $entry,
    array $visitedIds
): mixed {
    return schemaMethodCall($service, 'getEffectiveSchema', $entry, $visitedIds);
}

/**
 * Invoke the protected resolveGraphEntryIdsForEntity method on the service.
 *
 * @return array<array-key, mixed>
 */
function schemaOutputServiceInvokeResolveGraphEntryIdsForEntity(
    SchemaOutputService $service,
    EntryModel $entity
): array {
    // Get the method
    $method = (new ReflectionClass($service))->getMethod('resolveGraphEntryIdsForEntity');

    // Invoke the method
    $result = $method->invoke($service, $entity);

    // Return an empty array when the result is not an array
    if (! is_array($result)) {
        return [];
    }

    return $result;
}

/**
 * Invoke the protected resolveSingleReplicatorRowToValue method by reference.
 *
 * @param  array<string, mixed>  $row  One replicator row to resolve
 * @param  array<int, string>  $graphEntryIds  Entry ids already in the graph
 * @param  array<int, string>  $visitedIds  Entry ids currently being visited
 * @param  array<int, string>  $emittedEntryIds  Entry ids with full nodes emitted (by reference)
 * @param  array<string, bool>  $emittedNodeIds  Node @id values already emitted (by reference)
 * @param  array<string, bool>  $materializedFullNodeAtIds  Full nodes known after shared dedupe (by reference)
 * @param  array<string, mixed>  $antlersContext  Optional antlers context overrides
 * @return mixed Parsed row value, decoded JSON, or null (reflection-typed)
 */
function schemaOutputServiceInvokeResolveSingleReplicatorRowToValue(
    SchemaOutputService $service,
    array $row,
    mixed $contextEntity,
    array $graphEntryIds,
    array $visitedIds,
    array &$emittedEntryIds,
    array &$emittedNodeIds,
    array &$materializedFullNodeAtIds,
    array $antlersContext
): mixed {
    // Get the method
    $owner = schemaMethodOwner($service, 'resolveSingleReplicatorRowToValue');
    $method = new ReflectionMethod($owner, 'resolveSingleReplicatorRowToValue');

    // Invoke the method with emitter arrays passed by reference
    return $method->invokeArgs(
        $owner,
        [
            $row,
            $contextEntity,
            $graphEntryIds,
            $visitedIds,
            &$emittedEntryIds,
            &$emittedNodeIds,
            &$materializedFullNodeAtIds,
            $antlersContext,
            null,
        ]
    );
}

/**
 * Mock taxonomy term used as the sole result of the credentials query.
 *
 * @return TermContract&SchemaOutputServiceTitledTerm&MockInterface Mock term whose `title()` returns M.D.
 */
function schemaOutputServiceTermsHydrationTermDouble(): TermContract&SchemaOutputServiceTitledTerm&MockInterface
{
    // Create a stand-in taxonomy term for the credentials query result
    $term = Mockery::mock(TermContract::class, SchemaOutputServiceTitledTerm::class);

    // Stub title() so Antlers can read an honorific-style suffix string
    $term->shouldReceive('title')->andReturn('M.D.');

    return $term;
}

/**
 * Mock Statamic query builder returning the given term from `get()`.
 *
 * @return StatamicQueryBuilderContract&MockInterface Mock builder for augmented credentials resolution
 */
function schemaOutputServiceTermsHydrationQueryDouble(
    TermContract $term
): StatamicQueryBuilderContract&MockInterface {
    // Create a stand-in Statamic query builder for augmented credentials
    $query = Mockery::mock(StatamicQueryBuilderContract::class);

    // Stub get() to mirror OrderedQueryBuilder hydration with one term
    $query->shouldReceive('get')->once()->andReturn(collect([$term]));

    return $query;
}

/**
 * Mock Statamic Value whose augmented `value()` is the term query builder.
 *
 * @return Value&MockInterface Mock field Value for the credentials handle
 */
function schemaOutputServiceTermsHydrationCredentialsValueDouble(
    StatamicQueryBuilderContract $query
): Value&MockInterface {
    // Create a stand-in Statamic field Value for the credentials handle
    $value = Mockery::mock(Value::class);

    // Stub value() to yield the term query builder, matching field augmentation
    $value->shouldReceive('value')->once()->andReturn($query);

    return $value;
}

/**
 * Mock blueprint field definition for a `terms_search_index` credentials field.
 *
 * @return Field&MockInterface Mock with handle `credentials` and type `terms_search_index`
 */
function schemaOutputServiceTermsHydrationCredentialsFieldDouble(): Field&MockInterface
{
    // Create a stand-in blueprint field row for credentials
    $field = Mockery::mock(Field::class);

    // Stub handle so hydration targets the credentials field name
    $field->shouldReceive('handle')->andReturn('credentials');

    // Stub type so hydration treats the field as terms_search_index
    $field->shouldReceive('type')->andReturn('terms_search_index');

    return $field;
}

/**
 * Mock Fields bag whose `all()` returns only the credentials field mock.
 *
 * @return Fields&MockInterface Mock fields collection for blueprint->fields()
 */
function schemaOutputServiceTermsHydrationFieldsDouble(
    Field $credentialsField
): Fields&MockInterface {
    // Create a stand-in Fields bag for blueprint->fields()
    $fields = Mockery::mock(Fields::class);

    // Stub all() for hydration walk plus overlay walk (same field list)
    $fields->shouldReceive('all')->twice()->andReturn(collect([$credentialsField]));

    return $fields;
}

/**
 * Mock blueprint whose `fields()` yields the credentials field setup.
 *
 * @return Blueprint&MockInterface Mock blueprint wired to fields and credentials field doubles
 */
function schemaOutputServiceTermsHydrationBlueprintDouble(): Blueprint&MockInterface
{
    // Create a stand-in blueprint for the entry stub
    $blueprint = Mockery::mock(Blueprint::class);

    // Stub fields() for hydration plus overlay passes (same Fields instance)
    $blueprint->shouldReceive('fields')->twice()->andReturn(
        schemaOutputServiceTermsHydrationFieldsDouble(
            schemaOutputServiceTermsHydrationCredentialsFieldDouble()
        )
    );

    // The podcast-episode signal (UAMS-Web/uams-statamic-archive#1611) reads `field('series')` off every entry
    // blueprint; a null field marks this a non-audio-series entry, so
    // `is_podcast_episode` stays false without a `Term::find` lookup.
    $blueprint->shouldReceive('field')->with('series')->andReturnNull();

    return $blueprint;
}

/**
 * Mock entry combining values(), blueprint, and augmented credentials.
 *
 * @param  string|list<string>  $credentialsRaw  Stored field value before hydration
 * @return EntryModel&MockInterface Partial mock with URL stubs for schema context merge
 */
function schemaOutputServiceTermsHydrationEntryDouble(
    Blueprint $blueprint,
    Value $credentialsValue,
    string|array $credentialsRaw = ['md']
): EntryModel&MockInterface {
    // Create a stand-in entry matching values()->all() shape before hydration
    $entry = Mockery::mock(EntryModel::class);

    // Stub id() as absent so the context memo keys on object identity (UAMS-Web/uams-statamic#1644)
    $entry->shouldReceive('id')->andReturnNull();

    // Stub values() with raw credential storage plus a distinct entry title
    $entry->shouldReceive('values')->once()->andReturn(collect([
        'credentials' => $credentialsRaw,
        'title' => 'Dr. Jane Q. Public',
    ]));

    // Stub blueprint() for terms hydration and overlay passes
    $entry->shouldReceive('blueprint')->andReturn($blueprint);

    // Stub augmentedValue for credentials with the provided Value double
    $entry->shouldReceive('augmentedValue')->with('credentials')->once()->andReturn($credentialsValue);

    // Stub absoluteUrl so mergeCanonicalUrlKeysIntoSchemaAntlersContext skips permalink
    $entry->shouldReceive('absoluteUrl')->andReturn(null);

    // Stub url so mergeCanonicalUrlKeysIntoSchemaAntlersContext skips relative url
    $entry->shouldReceive('url')->andReturn(null);

    return $entry;
}

/**
 * Build a mock entry for tests of schema Antlers terms-field hydration.
 *
 * @return EntryModel&MockInterface Partial mock with raw `credentials` slug list
 */
function schemaOutputServiceEntryMockForTermsHydration(): EntryModel&MockInterface
{
    // Wire blueprint, augmented Value, and term query doubles into one entry
    return schemaOutputServiceTermsHydrationEntryDouble(
        schemaOutputServiceTermsHydrationBlueprintDouble(),
        schemaOutputServiceTermsHydrationCredentialsValueDouble(
            schemaOutputServiceTermsHydrationQueryDouble(
                schemaOutputServiceTermsHydrationTermDouble()
            )
        ),
        ['md']
    );
}

/**
 * Same hydration wiring but credentials stored as one scalar slug string.
 *
 * @return EntryModel&MockInterface Entry mock with `credentials` as a scalar string
 */
function schemaOutputServiceEntryMockForTermsHydrationWithScalarSlug(): EntryModel&MockInterface
{
    // Wire the same doubles while augmented context uses a string slug
    return schemaOutputServiceTermsHydrationEntryDouble(
        schemaOutputServiceTermsHydrationBlueprintDouble(),
        schemaOutputServiceTermsHydrationCredentialsValueDouble(
            schemaOutputServiceTermsHydrationQueryDouble(
                schemaOutputServiceTermsHydrationTermDouble()
            )
        ),
        'md'
    );
}

/**
 * Replicator field double for nested `job_title` augmentation tests.
 */
function schemaOutputServiceNestedJobTitleReplicatorFieldDouble(): Field&MockInterface
{
    $field = Mockery::mock(Field::class);
    $field->shouldReceive('handle')->andReturn('job_title');
    $field->shouldReceive('type')->andReturn('replicator');

    return $field;
}

/**
 * schema_object field double that must be skipped during overlay augmentation.
 */
function schemaOutputServiceNestedJobTitleSchemaObjectFieldDouble(): Field&MockInterface
{
    $field = Mockery::mock(Field::class);
    $field->shouldReceive('handle')->andReturn('subject_schema');
    $field->shouldReceive('type')->andReturn('schema_object');

    return $field;
}

/**
 * Fields bag double listing the replicator and schema_object fields.
 */
function schemaOutputServiceNestedJobTitleOverlayFieldsDouble(): Fields&MockInterface
{
    $fields = Mockery::mock(Fields::class);
    $fields->shouldReceive('all')->twice()->andReturn(
        collect([
            schemaOutputServiceNestedJobTitleReplicatorFieldDouble(),
            schemaOutputServiceNestedJobTitleSchemaObjectFieldDouble(),
        ])
    );

    return $fields;
}

/**
 * Blueprint double wired to the nested job_title overlay fields bag.
 */
function schemaOutputServiceNestedJobTitleOverlayBlueprintDouble(): Blueprint&MockInterface
{
    $blueprint = Mockery::mock(Blueprint::class);
    $blueprint->shouldReceive('fields')->twice()->andReturn(
        schemaOutputServiceNestedJobTitleOverlayFieldsDouble()
    );

    // The podcast-episode signal (UAMS-Web/uams-statamic-archive#1611) reads `field('series')` off every entry
    // blueprint; a null field marks this a non-audio-series entry, so
    // `is_podcast_episode` stays false without a `Term::find` lookup.
    $blueprint->shouldReceive('field')->with('series')->andReturnNull();

    return $blueprint;
}

/**
 * Augmented job_title Value double yielding a composed role_title row.
 */
function schemaOutputServiceNestedJobTitleOverlayAugmentedJobTitleValueDouble(): Value&MockInterface
{
    $nestedTitle = [
        'value' => 'Chancellor',
        'configuration' => 'institutional_leadership',
    ];
    $jobTitleAugmented = [
        [
            'id' => 'set-id-1',
            'type' => 'institutional_leadership_role',
            'title' => $nestedTitle,
        ],
    ];

    $value = Mockery::mock(Value::class);
    $value->shouldReceive('value')->once()->andReturn($jobTitleAugmented);

    return $value;
}

/**
 * Raw values() collection for the nested job_title overlay entry double.
 *
 * @return Collection<string, mixed>
 */
function schemaOutputServiceNestedJobTitleEntryValuesCollection(): Collection
{
    /** @var Collection<string, mixed> $values */
    $values = collect([
        'job_title' => [['id' => 'set-id-1', 'type' => 'institutional_leadership_role']],
        'subject_schema' => ['schema_objects_entry' => '00000000-0000-0000-0000-000000000099'],
        'title' => 'Dr. Example',
    ]);

    return $values;
}

/**
 * Entry double combining values(), blueprint, and augmented job_title.
 *
 * @param  Collection<string, mixed>  $values
 */
function schemaOutputServiceNestedJobTitleStubEntry(
    Blueprint $blueprint,
    Value $jobTitleValue,
    Collection $values
): EntryModel&MockInterface {
    $entry = Mockery::mock(EntryModel::class);

    // Stub id() as absent so the context memo keys on object identity (UAMS-Web/uams-statamic#1644)
    $entry->shouldReceive('id')->andReturnNull();
    $entry->shouldReceive('values')->once()->andReturn($values);
    $entry->shouldReceive('blueprint')->andReturn($blueprint);
    $entry->shouldReceive('augmentedValue')->with('job_title')->once()->andReturn($jobTitleValue);
    $entry->shouldNotReceive('augmentedValue')->with('subject_schema');
    $entry->shouldReceive('absoluteUrl')->andReturn(null);
    $entry->shouldReceive('url')->andReturn(null);

    return $entry;
}

/**
 * Entry double for nested `job_title` augmentation + `schema_object` skip tests.
 */
function schemaOutputServiceNestedJobTitleOverlayEntryDouble(): EntryModel&MockInterface
{
    return schemaOutputServiceNestedJobTitleStubEntry(
        schemaOutputServiceNestedJobTitleOverlayBlueprintDouble(),
        schemaOutputServiceNestedJobTitleOverlayAugmentedJobTitleValueDouble(),
        schemaOutputServiceNestedJobTitleEntryValuesCollection()
    );
}

it('hydrates terms-like fields on a real certification fixture', function () {
    $term = TermFacade::find('certifications::american-board-of-orthopaedic-surgery-orthopaedic-surgery');

    if ($term === null) {
        ContentSubmodule::reportMissing('term certifications::american-board-of-orthopaedic-surgery-orthopaedic-surgery');
    }

    $service = schemaMethodOwner(app(SchemaOutputService::class), 'injectSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay');
    $method = new ReflectionMethod($service, 'injectSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay');
    $method->setAccessible(true);

    $context = [
        'activity' => collect([$term]),
    ];
    $antlersContext = ['activity' => true];

    $out = $method->invoke($service, $context, $antlersContext);

    $injected = data_get($out, SchemaOutputService::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM);

    expect($injected)->toBeInstanceOf(Fluent::class);

    $audience = $injected instanceof Fluent ? $injected->get('audience') : null;
    expect($audience)->toBeInstanceOf(Collection::class);
    expect($audience instanceof Collection ? $audience->isNotEmpty() : false)->toBeTrue();
    $firstAudienceTerm = $audience instanceof Collection ? $audience->first() : null;
    expect($firstAudienceTerm)->toBeInstanceOf(LocalizedTerm::class);
    expect($firstAudienceTerm instanceof LocalizedTerm ? $firstAudienceTerm->slug() : null)->toBe('orthopaedic-surgeons');
});
