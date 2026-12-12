<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Schema;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer;
use Statamic\Contracts\Data\Augmented;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Data;
use Statamic\Facades\Entry;
use Statamic\Facades\Term;
use Statamic\Globals\GlobalSet;
use Statamic\Globals\Variables;
use Statamic\Sites\Site;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdFragmentAtId;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;
use UAMSWeb\Aether\Schema\Templates\SchemaThingFromRelationshipResolver;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaThingFromRelationshipResolver::class);

/**
 * Pins the private helpers of {@see SchemaThingFromRelationshipResolver}
 * directly, through reflection, so each branch is asserted on its own rather
 * than through a whole relationship traversal.
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaThingFromRelationshipResolverHelpersTest.php
 */

/**
 * Build the resolver over mocked collaborators.
 */
function thingHelpersResolver(): SchemaThingFromRelationshipResolver
{
    $cascade = Mockery::mock(SchemaTemplatesCascadeService::class);
    $cascade->shouldIgnoreMissing();

    return new SchemaThingFromRelationshipResolver(
        Mockery::mock(SchemaOutputService::class),
        $cascade,
        new SchemaJsonLdAtIdDeduplication
    );
}

/**
 * Call a private resolver method.
 *
 * @param  string  $method  Method name.
 * @param  mixed  ...$args  Arguments.
 */
function thingHelpersCall(string $method, mixed ...$args): mixed
{
    return (new ReflectionMethod(SchemaThingFromRelationshipResolver::class, $method))
        ->invoke(thingHelpersResolver(), ...$args);
}

/**
 * The composition profile bag on the current request.
 *
 * @return array<string, mixed>
 */
function thingHelpersProfileBag(): array
{
    $bag = request()->attributes->get(JsonLdCompositionProfiler::REQUEST_JSON_LD_COMPOSITION_PROFILE);

    if (! \is_array($bag)) {
        return [];
    }

    /** @var array<string, mixed> $bag */
    return $bag;
}

/**
 * Replace the composition profile bag on the current request.
 */
function thingHelpersSetProfileBag(mixed $bag): void
{
    request()->attributes->set(JsonLdCompositionProfiler::REQUEST_JSON_LD_COMPOSITION_PROFILE, $bag);
}

/**
 * Run a callback with the `request` binding removed, then restore it.
 */
function thingHelpersWithoutRequest(Closure $callback): void
{
    $app = app();
    $request = $app['request'];
    $app->offsetUnset('request');

    try {
        expect($app->bound('request'))->toBeFalse();
        $callback();
    } finally {
        $app->instance('request', $request);
    }
}

beforeEach(function (): void {
    thingHelpersSetProfileBag(null);
});

// ---
// Profiling: counters, timings and the slowest-builds list
// ---

// ---
// Canonical @id resolution
// ---

/**
 * A real, unsaved taxonomy term with a taxonomy handle and a slug.
 */
function thingHelpersTaxonomyTerm(string $taxonomy, string $slug): TaxonomyTerm
{
    $term = new TaxonomyTerm;
    $term->taxonomy($taxonomy);
    $term->slug($slug);

    return $term;
}

/**
 * The fragment @id the resolver builds for a root-relative term path.
 */
function thingHelpersTermAtId(string $path): string
{
    return SchemaJsonLdFragmentAtId::atIdFromRootRelativePath($path);
}

/**
 * Build a mocked entry for canonical @id resolution.
 *
 * @param  array<string, mixed>  $returns  Method return values.
 */
function thingHelpersEntry(array $returns): EntryModel
{
    $entry = Mockery::mock(EntryModel::class);
    foreach ($returns + ['absoluteUrl' => null, 'url' => null, 'slug' => null, 'collectionHandle' => 'pages'] as $method => $value) {
        $entry->shouldReceive($method)->andReturn($value);
    }

    return $entry;
}

it('gives routeless subjects and specializations an @id from their slug', function (string $collection, string $prefix): void {
    $entry = thingHelpersEntry(['collectionHandle' => $collection, 'slug' => 'heart']);

    expect(thingHelpersCall('resolveCanonicalIdForEntity', $entry))->toBe(thingHelpersTermAtId($prefix.'heart'));
})->with([
    'subject matter' => ['subject_matter', '/subject-matter/'],
    'clinical specialization' => ['clinical_specializations', '/clinical-specializations/'],
]);

it('gives a routeless entry no @id without a usable slug or a known collection', function (array $returns): void {
    /** @var array<string, mixed> $returns */
    expect(thingHelpersCall('resolveCanonicalIdForEntity', thingHelpersEntry($returns)))->toBeNull();
})->with([
    'subject with an empty slug' => [['collectionHandle' => 'subject_matter', 'slug' => '']],
    'subject with a non-string slug' => [['collectionHandle' => 'subject_matter', 'slug' => 5]],
    'specialization with an empty slug' => [['collectionHandle' => 'clinical_specializations', 'slug' => '']],
    'specialization with a non-string slug' => [['collectionHandle' => 'clinical_specializations', 'slug' => 5]],
    'other collection' => [['collectionHandle' => 'pages', 'slug' => 'heart']],
]);

// ---
// Entity normalizers
// ---

/**
 * A mocked entry in a collection.
 *
 * @param  string|null  $collection  Collection handle, or null for none.
 */
function thingHelpersEntryIn(?string $collection, string $id = 'e1'): EntryModel&MockInterface
{
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn($id);
    $entry->shouldReceive('collection')->andReturn($collection === null
        ? null
        : tap(Mockery::mock(Collection::class), fn ($c) => $c->shouldReceive('handle')->andReturn($collection)));

    return $entry;
}

/**
 * A mocked taxonomy term in a taxonomy.
 */
function thingHelpersTermIn(string $taxonomy): TaxonomyTerm&MockInterface
{
    $term = Mockery::mock(TaxonomyTerm::class);
    $term->shouldReceive('taxonomy')->andReturn(tap(Mockery::mock(Taxonomy::class), fn ($t) => $t->shouldReceive('handle')->andReturn($taxonomy)));

    return $term;
}

/**
 * A mocked asset in a container.
 */
function thingHelpersAssetIn(string $container): Asset&MockInterface
{
    $asset = Mockery::mock(Asset::class);
    $asset->shouldReceive('container')->andReturn(tap(Mockery::mock(AssetContainer::class), fn ($c) => $c->shouldReceive('handle')->andReturn($container)));

    return $asset;
}

it('reads no asset when the metadata table cannot be queried', function (): void {
    Schema::connection('asset_metadata')->drop('assets_meta');
    Statamic\Facades\Asset::shouldReceive('find')->once()->andReturnNull();

    expect(thingHelpersCall('normalizeToAsset', 'a/x.jpg', null))->toBeNull();
});

// ---
// Context entity
// ---

/**
 * Bind a request for a URL whose route carries a `data` parameter.
 */
function thingHelpersBindRequest(mixed $routeData, string $url = 'https://example.test/page'): void
{
    $request = Request::create($url);
    $route = new Route('GET', '/page', []);
    $route->bind($request);
    if ($routeData !== null) {
        /** @var object|string $routeData */
        $route->setParameter('data', $routeData);
    }
    $request->setRouteResolver(fn (): Route => $route);
    app()->instance('request', $request);
}

/**
 * A mock whose site accessor returns a site with the given handle.
 *
 * @template T of object
 *
 * @param  class-string<T>  $class  Class to mock.
 * @return T&MockInterface
 */
function thingHelpersSited(string $class, string $method, mixed $handle): object
{
    $site = Mockery::mock(Site::class);
    $site->shouldReceive('handle')->andReturn($handle);

    /** @var T&MockInterface $mock */
    $mock = Mockery::mock($class);
    $mock->shouldReceive($method)->andReturn($site);

    return $mock;
}

// ---
// Template context and template id
// ---

/**
 * Build the resolver over the given collaborators.
 */
function thingHelpersResolverWith(?SchemaOutputService $output = null, ?SchemaTemplatesCascadeService $cascade = null): SchemaThingFromRelationshipResolver
{
    if ($cascade === null) {
        $cascade = Mockery::mock(SchemaTemplatesCascadeService::class);
        $cascade->shouldIgnoreMissing();
    }

    return new SchemaThingFromRelationshipResolver(
        $output ?? Mockery::mock(SchemaOutputService::class),
        $cascade,
        new SchemaJsonLdAtIdDeduplication
    );
}

/**
 * Call a private method on a given resolver.
 */
function thingHelpersCallOn(SchemaThingFromRelationshipResolver $resolver, string $method, mixed ...$args): mixed
{
    return (new ReflectionMethod(SchemaThingFromRelationshipResolver::class, $method))->invoke($resolver, ...$args);
}

// ---
// Source context and asset context
// ---

/**
 * A mocked asset with fixed data, augmented values and metadata.
 *
 * @param  array<string, mixed>  $returns  Method return values; a Throwable is thrown instead.
 */
function thingHelpersAsset(array $returns): Asset
{
    $asset = Mockery::mock(Asset::class);
    foreach ($returns as $method => $value) {
        $expectation = $asset->shouldReceive($method);
        $value instanceof Throwable ? $expectation->andThrow($value) : $expectation->andReturn($value);
    }

    return $asset;
}

// ---
// Direct mode collection
// ---

/**
 * Collect direct-mode targets through a resolver over mocked collaborators.
 *
 * @param  array<string, mixed>  $context  Antlers context.
 * @param  array<string, mixed>  $params  Tag parameters.
 * @return array<int, mixed>
 */
function thingHelpersDirect(array $context, array $params, EntryContract|TermContract|null $contextEntity = null): array
{
    /** @var array<int, mixed> $targets */
    $targets = thingHelpersCall('collectTargetsForDirectMode', $context, $params, $contextEntity);

    return $targets;
}

/**
 * A real, unsaved entry with an id and stored field data.
 *
 * @param  array<string, mixed>  $data  Stored field data.
 */
function thingHelpersRealEntry(string $id, array $data): EntryModel
{
    $entry = new EntryModel;
    $entry->id($id);
    $entry->collection('pages');
    $entry->data($data);

    return $entry;
}

// ---
// Secondary mode collection
// ---

/**
 * Collect secondary-mode targets.
 *
 * @param  array<string, mixed>  $context  Antlers context.
 * @param  array<string, mixed>  $params  Tag parameters.
 * @return array<int, mixed>
 */
function thingHelpersSecondary(array $context, array $params): array
{
    /** @var array<int, mixed> $targets */
    $targets = thingHelpersCall('collectTargetsForSecondaryMode', $context, $params);

    return $targets;
}

/**
 * A mocked entry in a collection whose fields return fixed values.
 *
 * @param  array<string, mixed>  $values  Field values by handle.
 */
function thingHelpersEntryWith(string $collection, array $values, string $id = 'e'): EntryModel
{
    $entry = thingHelpersEntryIn($collection, $id);
    $entry->shouldReceive('value')->andReturnUsing(fn (string $h): mixed => $values[$h] ?? null);

    return $entry;
}

// ---
// Tertiary mode collection
// ---

/**
 * Collect tertiary-mode targets.
 *
 * @param  array<string, mixed>  $context  Antlers context.
 * @param  array<string, mixed>  $params  Tag parameters.
 * @return array<int, mixed>
 */
function thingHelpersTertiary(array $context, array $params): array
{
    /** @var array<int, mixed> $targets */
    $targets = thingHelpersCall('collectTargetsForTertiaryMode', $context, $params);

    return $targets;
}

/**
 * A mocked taxonomy term in a taxonomy whose default-locale fields return fixed values.
 *
 * @param  array<string, mixed>  $values  Field values by handle.
 */
function thingHelpersTermWith(string $taxonomy, array $values): TaxonomyTerm
{
    $term = thingHelpersTermIn($taxonomy);
    $localized = Mockery::mock(LocalizedTerm::class);
    $localized->shouldReceive('value')->andReturnUsing(fn (string $h): mixed => $values[$h] ?? null);
    $term->shouldReceive('inDefaultLocale')->andReturn($localized);

    return $term;
}

// ---
// Global mode collection
// ---

/**
 * Register a global set whose current-site variables hold the given values.
 *
 * @param  array<string, mixed>  $values  Variable values by handle.
 */
function thingHelpersGlobalSet(string $handle, array $values): void
{
    $variables = Mockery::mock(Variables::class);
    $variables->shouldReceive('get')->andReturnUsing(fn (string $h): mixed => $values[$h] ?? null);
    $set = Mockery::mock(GlobalSet::class);
    $set->shouldReceive('inCurrentSite')->andReturn($variables);
    Statamic\Facades\GlobalSet::shouldReceive('findByHandle')->with($handle)->andReturn($set);
}
