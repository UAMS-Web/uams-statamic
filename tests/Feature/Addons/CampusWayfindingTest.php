<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\CampusWayfinding\FloorPlans\FloorPlanContainer;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;

/**
 * The campus wayfinding add-on as this site sets it up (#2441): its places and route
 * endpoints answer for the site's facilities, and it adds no page, block or asset container.
 *
 * @command php artisan test --compact tests/Feature/Addons/CampusWayfindingTest.php
 */
uses(StacheIsolatedTestCase::class);

/**
 * Save a building of the site's facilities collection.
 *
 * @param  ?array{lat: float, lng: float}  $point
 */
function campusWayfindingBuilding(string $id, string $title, ?array $point, bool $published = true): void
{
    $entry = Entry::make();
    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id($id);
    $entry->collection('points_of_interest');
    $entry->blueprint('building');
    $entry->locale('default');
    $entry->slug($id);
    $entry->published($published);
    $entry->data(['title' => $title, 'map' => $point]);
    $entry->saveQuietly();
}

beforeEach(function (): void {
    // One site with its facilities, two of them on the fixture's walkway
    Site::setSites(['default' => ['name' => 'Starfleet', 'url' => 'http://localhost/', 'locale' => 'en_US']]);
    app()->forgetInstance(CollectionRepository::class);
    Collection::clearResolvedInstance(CollectionRepository::class);
    $facilities = Collection::make('points_of_interest');
    $facilities->sites(['default']);
    $facilities->save();
    campusWayfindingBuilding('sickbay', 'Sickbay', ['lat' => 34.749, 'lng' => -92.32]);
    campusWayfindingBuilding('bridge', 'Bridge', ['lat' => 34.749, 'lng' => -92.318]);
    campusWayfindingBuilding('brig', 'Brig', null);
    campusWayfindingBuilding('shuttle-bay', 'Shuttle bay', ['lat' => 34.749, 'lng' => -92.319], false);
});

it('lists the published facilities of the site', function (): void {
    $response = $this->getJson('/!/aether-campus-wayfinding/places');

    $response->assertOk()->assertJsonPath('status', 'ok');
    expect($response->json('places.*.id'))->toBe(['bridge', 'brig', 'sickbay'])
        ->and($response->json('places.0.kind'))->toBe('building')
        ->and($response->json('places.0.lat'))->toBe(34.749)
        ->and($response->json('places.0.lng'))->toBe(-92.318)
        ->and($response->json('places.1.lat'))->toBeNull();
})->coversNothing();

it('answers that routes are unavailable while there is no walkways file', function (): void {
    config(['aether-campus-wayfinding.routing.paths' => 'tests/Fixtures/CampusWayfinding/missing.geojson']);

    $this->getJson('/!/aether-campus-wayfinding/route?from=sickbay&to=bridge')
        ->assertServiceUnavailable()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('reason', 'unavailable');
})->coversNothing();

it('answers a route once there is a walkways file', function (): void {
    config(['aether-campus-wayfinding.routing.paths' => 'tests/Fixtures/CampusWayfinding/walkways.geojson']);

    $response = $this->getJson('/!/aether-campus-wayfinding/route?from=sickbay&to=bridge');

    $response->assertOk()->assertJsonPath('status', 'ok');
    expect($response->json('route.steps'))->not->toBeEmpty()
        ->and($response->json('route.geometry.coordinates.0'))->toBe([-92.32, 34.749]);
})->coversNothing();

it('lists no QR code while the site keeps none', function (): void {
    $this->getJson('/!/aether-campus-wayfinding/anchors')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('anchors', []);
})->coversNothing();

it('reads the walkways from the content submodule', function (): void {
    expect(config('aether-campus-wayfinding.routing.paths'))->toBe('content/wayfinding/walkways.geojson');
})->coversNothing();

it('adds the endpoints to the site and no page, block or asset container', function (): void {
    $names = array_filter(array_keys(Route::getRoutes()->getRoutesByName()), static fn (string $name): bool => str_contains($name, 'campus-wayfinding'));

    expect(array_values($names))->toEqualCanonicalizing([
        'statamic.aether-campus-wayfinding.anchors',
        'statamic.aether-campus-wayfinding.beacons',
        'statamic.aether-campus-wayfinding.places',
        'statamic.aether-campus-wayfinding.route',
    ])
        // The first shows the registry is filled, so the second can miss the block
        ->and(app(BlockRegistry::class)->handles(BlockRegistry::BLOCK))->not->toBeEmpty()
        ->and(app(BlockRegistry::class)->handles(BlockRegistry::BLOCK))->not->toContain('uamsweb_block_campus_map')
        ->and(FloorPlanContainer::ensure())->toBeNull();
})->coversNothing();
