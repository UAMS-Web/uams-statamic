<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Blink;
use Statamic\Facades\Entry;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Location JSON-LD: a mobile unit publishes no address and no coordinates (UAMS-Web/uams-statamic#2132).
 *
 * A mobile unit's stored address and map pin are where the unit is based, not where patients are
 * seen, so the page hides them (UAMS-Web/aether-clinical#231). The location node has three sources
 * of that place: its own `address` and `geo`, and `containedInPlace`, which nests the linked
 * building's `Place` with the building's address. Each case pairs the mobile unit with a location
 * that differs only in its `location_types` term and still emits all three.
 *
 * The schema templates ship in the `content/` submodule. The locations, building and post are
 * in-memory fixtures, so no content is saved.
 * The subject is a stored template, not a class, so the tests declare `coversNothing()`.
 *
 * @command php artisan test --compact tests/Feature/SchemaJsonLdLocationMobileUnitTest.php
 */
uses(TestCase::class, MockeryPHPUnitIntegration::class);

/** The `post`/`news_release`/`audio` Article node, whose `about` nests the linked locations. */
const MOBILE_UNIT_POST_ARTICLE_NODE = '81576578-6d83-45a7-88bf-ead06a9443cc';

/** The street of the fixture location's own address. */
const MOBILE_UNIT_OWN_STREET = '100 Example Base Road';

/** The latitude of the fixture location's own map pin. */
const MOBILE_UNIT_OWN_LATITUDE = 34.1234567;

/** The street of the fixture building the location is linked to. */
const MOBILE_UNIT_BUILDING_STREET = '200 Example Building Drive';

beforeEach(function (): void {
    useProductionJsonLdFragmentCacheRegime();

    // Bind a request so @id resolution has a host to anchor on.
    app()->instance('request', Request::create('http://uams-statamic.test/', 'GET'));
    Blink::flush();
});

/**
 * Field data for a location with its own address, map pin and linked building, carrying the given
 * `location_types` term. `Entry::find()` is partially mocked to return the building.
 *
 * @return array<string, mixed>
 */
function mobileUnitLocationData(string $locationType): array
{
    /** @var StatamicEntry $building */
    $building = Entry::make();
    $building->collection('points_of_interest');
    $building->locale('health');
    $building->id('fixture-mobile-unit-building');
    $building->slug('fixture-mobile-unit-building');
    $building->data([
        'title' => 'Example Building',
        'address' => [
            'preset' => 'american',
            'street_address' => MOBILE_UNIT_BUILDING_STREET,
            'city' => 'Little Rock',
            'state_province_region' => 'AR',
            'postal_code' => '72205',
        ],
    ]);

    Entry::partialMock()->shouldReceive('find')->with('fixture-mobile-unit-building')->andReturn($building);

    return [
        'id' => 'fixture-mobile-unit',
        'title' => 'Example Mobile Unit',
        'phone' => '501-555-1234',
        'location_types' => [$locationType],
        'address' => [
            'preset' => 'american',
            'street_address' => MOBILE_UNIT_OWN_STREET,
            'city' => 'Little Rock',
            'state_province_region_american' => 'AR',
            'postal_code' => '72205',
        ],
        'map' => ['lat' => MOBILE_UNIT_OWN_LATITUDE, 'lng' => -92.1234567, 'zoom' => 16],
        'facility_query' => true,
        'facility' => 'fixture-mobile-unit-building',
    ];
}

it('omits the address, coordinates and linked building for a mobile unit', function (?string $subtype): void {
    $data = mobileUnitLocationData('mobile-unit');
    if ($subtype !== null) {
        $data['schema_medicalorganization_subtype'] = $subtype;
    }

    /** @var array<string, mixed> $node */
    $node = buildLocationNode($data);

    expect($node)->not->toHaveKey('address')
        ->not->toHaveKey('geo')
        ->not->toHaveKey('containedInPlace')
        // The unit itself is still described, with its contact information.
        ->and($node['name'])->toBe('Example Mobile Unit')
        ->and($node['telephone'])->toBe('501-555-1234');
})->with([
    'no subtype' => [null],
    'MedicalClinic' => ['MedicalClinic'],
    'DiagnosticLab' => ['DiagnosticLab'],
])->coversNothing();

it('keeps the address, coordinates and linked building for any other location', function (?string $subtype): void {
    $data = mobileUnitLocationData('clinic');
    if ($subtype !== null) {
        $data['schema_medicalorganization_subtype'] = $subtype;
    }

    /** @var array{address: array{address: array<string, mixed>}, geo: array<string, mixed>, containedInPlace: array{address: array{address: array<string, mixed>}}} $node */
    $node = buildLocationNode($data);

    expect($node['address']['address']['streetAddress'])->toBe(MOBILE_UNIT_OWN_STREET)
        ->and($node['geo']['latitude'])->toBe(MOBILE_UNIT_OWN_LATITUDE)
        ->and($node['containedInPlace']['address']['address']['streetAddress'])->toBe(MOBILE_UNIT_BUILDING_STREET);
})->with([
    'no subtype' => [null],
    'MedicalClinic' => ['MedicalClinic'],
    'DiagnosticLab' => ['DiagnosticLab'],
])->coversNothing();

it('omits a mobile unit address and coordinates from an article that links the unit', function (string $locationType, bool $published): void {
    // The location node is nested in the article's `about`, so the flag has to be read from the
    // location, not from the page being rendered.
    $location = locationFixture(mobileUnitLocationData($locationType));
    $location->blueprint('location');
    Entry::partialMock()->shouldReceive('find')->with('fixture-mobile-unit')->andReturn($location);

    /** @var StatamicEntry $post */
    $post = Entry::make();
    $post->collection('posts');
    $post->blueprint('post');
    $post->locale('health');
    $post->id('fixture-mobile-unit-post');
    $post->slug('fixture-mobile-unit-post');
    $post->data(['title' => 'Example Post', 'clinical_locations' => ['fixture-mobile-unit']]);

    $node = app(SchemaOutputService::class)->buildStandaloneSchemaObjectNode(MOBILE_UNIT_POST_ARTICLE_NODE, $post);
    $json = (string) json_encode($node['about'] ?? null);

    expect($json)->toContain('Example Mobile Unit')
        ->and(str_contains($json, MOBILE_UNIT_OWN_STREET))->toBe($published)
        ->and(str_contains($json, (string) MOBILE_UNIT_OWN_LATITUDE))->toBe($published)
        ->and(str_contains($json, MOBILE_UNIT_BUILDING_STREET))->toBe($published);
})->with([
    'mobile unit' => ['mobile-unit', false],
    'any other location' => ['clinic', true],
])->coversNothing();
