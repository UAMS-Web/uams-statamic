<?php

declare(strict_types=1);

use App\Http\Middleware\ShareHomepageCache;
use App\Models\Asset;
use App\Providers\SchemaServiceProvider;
use App\Services\OnetWebServices\OnetOccupationOverviewService;
use App\Support\SchemaAssetPathIndex;
use Illuminate\Routing\Router;
use Statamic\Entries\Entry;
use Statamic\Events\UrlInvalidated;
use Statamic\Facades\Collection;
use Statamic\Fields\Blueprint;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\Middleware\Cache;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Contracts\AssetPathIndex;
use UAMSWeb\Aether\Schema\Contracts\OccupationOverview;
use UAMSWeb\Aether\Schema\Http\Middleware\MarkIncompleteSchemaUncacheable;

uses(TestCase::class);

covers(SchemaServiceProvider::class, SchemaAssetPathIndex::class);

it('connects Aether Schema to the site services and preserves shared homepage caching', function (): void {
    $contracts = [AssetPathIndex::class, OccupationOverview::class, Cache::class];

    expect(array_map(static fn (string $contract): string => app($contract)::class, $contracts))->toBe([
        SchemaAssetPathIndex::class,
        OnetOccupationOverviewService::class,
        ShareHomepageCache::class,
    ]);
});

it('finds the asset container for a bare path from the site index', function (): void {
    Asset::query()->insert([
        'container' => 'images',
        'folder' => 'schema-probe',
        'basename' => 'portrait.jpg',
        'filename' => 'portrait',
        'extension' => 'jpg',
        'path' => 'schema-probe/portrait.jpg',
    ]);

    $index = app(AssetPathIndex::class);

    expect($index->containerForPath('schema-probe/portrait.jpg'))->toBe('images')
        ->and($index->containerForPath('schema-probe/missing.jpg'))->toBeNull();
});

it('finds no container for a path the site index stores without one', function (): void {
    Asset::query()->insert([
        'container' => '',
        'folder' => 'schema-probe',
        'basename' => 'unfiled.jpg',
        'filename' => 'unfiled',
        'extension' => 'jpg',
        'path' => 'schema-probe/unfiled.jpg',
    ]);

    expect(app(AssetPathIndex::class)->containerForPath('schema-probe/unfiled.jpg'))->toBeNull();
});

it('resolves the add-on blueprint for an entry with the existing short blueprint handle', function (): void {
    $collection = Collection::make('schema_objects');
    $entry = mustBe(Entry::class, (new Entry)->collection($collection), 'a schema object entry');
    $entry->blueprint('schema_object');

    $blueprint = mustBe(Blueprint::class, $entry->blueprint(), 'the add-on schema object blueprint');

    expect($blueprint->handle())->toBe('schema_object')
        ->and($blueprint->fields()->all()->has('schema'))->toBeTrue();
});

it('runs the add-on schema guard once inside Statamic page caching', function (): void {
    $middleware = mustBeArray(app(Router::class)->getMiddlewareGroups()['statamic.web'] ?? null, 'Statamic web middleware');
    $cache = array_search(Cache::class, $middleware, true);
    $guard = array_search(MarkIncompleteSchemaUncacheable::class, $middleware, true);

    expect(array_keys($middleware, MarkIncompleteSchemaUncacheable::class, true))->toHaveCount(1)
        ->and($cache)->toBeInt()
        ->and($guard)->toBeInt()
        ->and($guard > $cache)->toBeTrue();
});

it('clears only the matching Health slash address once in the application cache', function (): void {
    config([
        'app.url' => 'https://example.test/',
        'statamic.static_caching.strategy' => 'half',
    ]);
    $cacher = Mockery::mock(Cacher::class);
    $cacher->shouldReceive('invalidateUrl')->once()->with('https://example.test/health/');
    app()->instance(Cacher::class, $cacher);

    event(new UrlInvalidated('/health', 'https://example.test'));
    event(new UrlInvalidated('/health/', 'https://example.test'));
    event(new UrlInvalidated('/health', 'https://another.test'));
});

it('does not change the file cache when a Health address is cleared', function (): void {
    config([
        'app.url' => 'https://example.test',
        'statamic.static_caching.strategy' => 'full',
    ]);
    $cacher = Mockery::mock(Cacher::class);
    $cacher->shouldReceive('invalidateUrl')->never();
    app()->instance(Cacher::class, $cacher);

    event(new UrlInvalidated('/health', 'https://example.test'));
});
