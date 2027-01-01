<?php

declare(strict_types=1);

use Illuminate\Http\Response;
use Illuminate\Support\Collection as IlluminateCollection;
use Illuminate\Support\Facades\Route;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\StaticCaching\DefaultUrlExcluder;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\CampusWayfinding\Actions\DownloadAnchorQrCode;
use UAMSWeb\Aether\CampusWayfinding\Anchors\AnchorDirectory;
use UAMSWeb\Aether\CampusWayfinding\FloorPlans\FloorPlanContainer;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;

use function Pest\Laravel\get;

/**
 * The campus wayfinding add-on as this site sets it up (#2441): its places and route
 * endpoints answer for the site's facilities, a posted QR code opens a page that names its
 * place (#2467), and it adds no other page, no block and no asset container.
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

/**
 * Save a QR code start point at a place, as an editor does, and return it with its code.
 */
function campusWayfindingStartPoint(string $place): ConcreteEntry
{
    // The collection's blueprint is the add-on's
    if (Collection::find(AnchorDirectory::COLLECTION) === null) {
        $startPoints = Collection::make(AnchorDirectory::COLLECTION);
        $startPoints->sites(['default']);
        $startPoints->save();
    }

    $entry = mustBe(ConcreteEntry::class, Entry::make(), 'the start point entry');
    $entry->collection(AnchorDirectory::COLLECTION);
    $entry->locale('default');
    $entry->slug('start-point-'.$place);
    $entry->published(true);
    $entry->data(['title' => 'By the lift', 'place' => $place]);
    $entry->save();

    return $entry;
}

/**
 * The HTML of the page a code opens.
 */
function campusWayfindingCodePage(string $code): string
{
    // The layout's navigation reads the `pages` structure
    $pages = Collection::make('pages');
    $pages->title('Pages');
    $pages->sites(['default']);
    $pages->routes('/{slug}');
    $pages->structureContents(['root' => true]);
    $pages->save();

    return (string) get('/campus/at/'.$code)->assertOk()->getContent();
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

it('gives a new start point a code, and lists that code with the id of its place', function (): void {
    $code = mustBeString(campusWayfindingStartPoint('sickbay')->get('code'), 'the code');

    $this->getJson('/!/aether-campus-wayfinding/anchors')
        ->assertOk()
        ->assertJsonPath('anchors', [['code' => $code, 'place' => 'sickbay']]);
})->coversNothing();

it('serves the add-on\'s fields for a start point', function (): void {
    $blueprint = mustBe(Blueprint::class, campusWayfindingStartPoint('sickbay')->blueprint(), 'the start point blueprint');
    $fields = mustBe(IlluminateCollection::class, $blueprint->fields()->all(), 'the blueprint fields');

    expect($fields->keys()->all())->toContain('title', 'place', 'code', 'retired');
})->coversNothing();

it('offers the QR code download on a start point, holding the address of its page', function (): void {
    $startPoint = campusWayfindingStartPoint('sickbay');
    $action = new DownloadAnchorQrCode;

    expect($action->visibleTo($startPoint))->toBeTrue();

    $file = mustBe(Response::class, $action->download(collect([$startPoint]), ['format' => 'svg', 'size' => 300]), 'the QR code file');
    expect((string) $file->getContent())
        ->toContain('/campus/at/'.mustBeString($startPoint->get('code'), 'the code'))
        ->toContain('Sickbay');
})->coversNothing();

it('names the place on the page a code in use opens, inside the site layout', function (): void {
    campusWayfindingBuilding('ten-forward', 'Bar & <em>Grill</em>', null);
    $html = campusWayfindingCodePage(mustBeString(campusWayfindingStartPoint('ten-forward')->get('code'), 'the code'));

    // The site's header and footer surround one heading, which prints the name as text
    expect($html)->toMatch('#<header.*id="genesis-content".*<h1>You are at Bar &amp; &lt;em&gt;Grill&lt;/em&gt;</h1>.*<footer#s')
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toMatch('#<title>\s*You are at Bar#')
        // There are no walkways to route over, so the page promises no route
        ->and($html)->not->toContain('data-campus-map');
})->coversNothing();

it('says a retired code is not in use, and leaves it out of the list', function (): void {
    $startPoint = campusWayfindingStartPoint('sickbay');
    $startPoint->set('retired', true);
    $startPoint->save();

    $html = campusWayfindingCodePage(mustBeString($startPoint->get('code'), 'the code'));

    expect($html)->toContain('<h1>Code not in use</h1>')
        ->toContain('id="error-search-heading"')
        ->not->toContain('Sickbay');
    $this->getJson('/!/aether-campus-wayfinding/anchors')->assertJsonPath('anchors', []);
})->coversNothing();

it('says a code nobody issued is not in use', function (): void {
    campusWayfindingStartPoint('sickbay');

    expect(campusWayfindingCodePage('not-a-code'))->toContain('<h1>Code not in use</h1>')
        ->not->toContain('Sickbay');
})->coversNothing();

it('keeps the pages of the codes out of the page cache', function (): void {
    $excluder = new DefaultUrlExcluder('http://localhost', config()->array('statamic.static_caching.exclude.urls'));

    expect($excluder->isExcluded('http://localhost/campus/at/abcdefgh'))->toBeTrue()
        ->and($excluder->isExcluded('http://localhost/campus'))->toBeFalse();
})->coversNothing();

it('reads the walkways from the content submodule', function (): void {
    expect(config('aether-campus-wayfinding.routing.paths'))->toBe('content/wayfinding/walkways.geojson');
})->coversNothing();

it('adds the endpoints and the QR code page to the site, and no other page, block or asset container', function (): void {
    $names = array_filter(array_keys(Route::getRoutes()->getRoutesByName()), static fn (string $name): bool => str_contains($name, 'campus-wayfinding'));

    expect(array_values($names))->toEqualCanonicalizing([
        'aether-campus-wayfinding.anchor',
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
