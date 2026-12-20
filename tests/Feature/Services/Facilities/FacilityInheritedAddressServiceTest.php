<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Fields\Blueprint;
use Tests\TestCase;
use UAMSWeb\Aether\Campus\Services\FacilityInheritedAddressService;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * Unit tests for `FacilityInheritedAddressService`: the street address, city, state and
 * postal code resolvers.
 *
 * @covers \UAMSWeb\Aether\Campus\Services\FacilityInheritedAddressService
 *
 * The service moved to `uams-web/aether-campus` (UAMS-Web/uams-statamic#1613). These
 * stay in the site because the add-on's own suite lacks several of them: the vanishing
 * ancestor, the own and inherited state and postal code, the blank state and postal code,
 * and the blueprint with no handle, which the add-on reads as an empty string.
 *
 * @command  php artisan test --compact tests/Feature/Services/Facilities/FacilityInheritedAddressServiceTest.php
 */
it('returns a building entry own street address', function () {
    $building = makeFacilityEntry('b1', 'building', null, ['address' => ['street_address' => '4301 W. Markham St.']]);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($building))
        ->toBe('4301 W. Markham St.');
});

it('returns a parking division own address when the toggle is on', function () {
    $parking = makeFacilityEntry('pk1', 'parking_division', null, [
        'streetaddress_query' => true,
        'address' => ['street_address' => '4401 Shuffield Drive'],
    ]);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($parking))
        ->toBe('4401 Shuffield Drive');
});

it('inherits the parent address for a parking division with the toggle off', function () {
    $facility = makeFacilityEntry('fac1', 'parking_facility', null, ['address' => ['street_address' => '2422 N. Thompson St.']]);
    $parkingPage = makePage('fac1');
    $parking = makeFacilityEntry('pk1', 'parking_division', $parkingPage, ['streetaddress_query' => false]);

    EntryFacade::shouldReceive('findOrFail')->with('pk1')->andReturn($parking);
    EntryFacade::shouldReceive('find')->with('fac1')->andReturn($facility);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($parking))
        ->toBe('2422 N. Thompson St.');
});

it('inherits the parent building address for a wing with no address fields', function () {
    $building = makeFacilityEntry('bldg1', 'building', null, ['address' => ['street_address' => '4301 W. Markham St.']]);
    $wingPage = makePage('bldg1');
    $wing = makeFacilityEntry('wing1', 'building_division', $wingPage, ['address' => ['street_address' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('wing1')->andReturn($wing);
    EntryFacade::shouldReceive('find')->with('bldg1')->andReturn($building);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($wing))
        ->toBe('4301 W. Markham St.');
});

it('resolves a multi-level inherited address from the nearest ancestor with one', function () {
    $top = makeFacilityEntry('top', 'building', null, ['address' => ['street_address' => '123 Main St.']]);
    $midPage = makePage('top');
    $mid = makeFacilityEntry('mid', 'building_division', $midPage, ['address' => ['street_address' => null]]);
    $wingPage = makePage('mid');
    $wing = makeFacilityEntry('wing', 'building_division', $wingPage, ['address' => ['street_address' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('wing')->andReturn($wing);
    EntryFacade::shouldReceive('find')->with('mid')->andReturn($mid);
    EntryFacade::shouldReceive('find')->with('top')->andReturn($top);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($wing))
        ->toBe('123 Main St.');
});

it('returns null when no ancestor carries a street address', function () {
    $topPage = null;
    $top = makeFacilityEntry('top', 'building_division', $topPage, ['address' => ['street_address' => null]]);
    $wingPage = makePage('top');
    $wing = makeFacilityEntry('wing', 'building_division', $wingPage, ['address' => ['street_address' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('wing')->andReturn($wing);
    EntryFacade::shouldReceive('find')->with('top')->andReturn($top);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($wing))
        ->toBeNull();
});

it('returns null without error for an addressless entry that has no ancestors', function () {
    $orphan = makeFacilityEntry('orphan', 'building_division', null, ['address' => ['street_address' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('orphan')->andReturn($orphan);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($orphan))
        ->toBeNull();
});

it('ignores a blank own street address and inherits instead', function () {
    $building = makeFacilityEntry('bldg', 'building', null, ['address' => ['street_address' => '4301 W. Markham St.']]);
    $childPage = makePage('bldg');
    // A building-complex child whose own street address is whitespace-only must inherit.
    $child = makeFacilityEntry('child', 'building_complex', $childPage, ['address' => ['street_address' => '   ']]);

    EntryFacade::shouldReceive('findOrFail')->with('child')->andReturn($child);
    EntryFacade::shouldReceive('find')->with('bldg')->andReturn($building);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($child))
        ->toBe('4301 W. Markham St.');
});

it('returns null without walking when the entry has no usable id', function () {
    $blueprint = Mockery::mock(Blueprint::class);
    $blueprint->shouldReceive('handle')->andReturn('building_division');

    // An addressless entry whose id() is not a scalar cannot resolve ancestors.
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('id')->andReturn(null);
    $entry->shouldReceive('blueprint')->andReturn($blueprint);
    $entry->shouldReceive('get')->with('address')->andReturn(null);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($entry))->toBeNull();
});

it('skips an ancestor id that no longer resolves to an entry', function () {
    // The structural parent points at a now-deleted entry: AncestorIds
    // still returns its id, but loading it yields null and must be skipped.
    $ghostPage = makePage('ghost');
    $wing = makeFacilityEntry('wing', 'building_division', $ghostPage, ['address' => ['street_address' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('wing')->andReturn($wing);
    EntryFacade::shouldReceive('find')->with('ghost')->andReturnNull();

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($wing))->toBeNull();
});

it('treats a null blueprint as no handle and reads the own address', function () {
    // A degenerate entry with no blueprint must not error; the parking toggle gate
    // is simply skipped and the own street address is returned.
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('blueprint')->andReturnNull();
    $entry->shouldReceive('get')->with('address')->andReturn(['street_address' => '5 Oak St.']);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($entry))->toBe('5 Oak St.');
});

it('treats a blueprint with no handle as ungated and reads the own address', function () {
    $blueprint = Mockery::mock(Blueprint::class);
    $blueprint->shouldReceive('handle')->andReturnNull();

    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('blueprint')->andReturn($blueprint);
    $entry->shouldReceive('get')->with('address')->andReturn(['street_address' => '6 Elm St.']);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($entry))->toBe('6 Elm St.');
});

it('returns a building_complex own address even when an ancestor has a different one', function () {
    // Own address must win — the walk must not even be consulted.
    $ancestor = makeFacilityEntry('anc', 'building', null, ['address' => ['street_address' => '999 Ancestor Rd.']]);
    $complexPage = makePage('anc');
    $complex = makeFacilityEntry('bc', 'building_complex', $complexPage, ['address' => ['street_address' => '100 Complex Ave.']]);

    EntryFacade::shouldReceive('findOrFail')->with('bc')->andReturn($complex);
    EntryFacade::shouldReceive('find')->with('anc')->andReturn($ancestor);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($complex))
        ->toBe('100 Complex Ave.');
});

it('returns a parking_facility own address', function () {
    $parkingFacility = makeFacilityEntry('pf', 'parking_facility', null, ['address' => ['street_address' => '200 Park Blvd.']]);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($parkingFacility))
        ->toBe('200 Park Blvd.');
});

it('inherits when a parking_division toggle is on but its own address is blank', function () {
    $building = makeFacilityEntry('fac', 'building', null, ['address' => ['street_address' => '300 Real St.']]);
    $parkingPage = makePage('fac');
    $parking = makeFacilityEntry('pk', 'parking_division', $parkingPage, [
        'streetaddress_query' => true,
        'address' => ['street_address' => ''],
    ]);

    EntryFacade::shouldReceive('findOrFail')->with('pk')->andReturn($parking);
    EntryFacade::shouldReceive('find')->with('fac')->andReturn($building);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($parking))
        ->toBe('300 Real St.');
});

it('skips a toggle-off parking_division ancestor that stores an address', function () {
    $top = makeFacilityEntry('top', 'building', null, ['address' => ['street_address' => '500 Real Ave.']]);
    $midPage = makePage('top');
    // A toggle-off parking_division ancestor with a stored address must be skipped, not leaked.
    $mid = makeFacilityEntry('mid', 'parking_division', $midPage, [
        'streetaddress_query' => false,
        'address' => ['street_address' => '999 Skip Me.'],
    ]);
    $wingPage = makePage('mid');
    $wing = makeFacilityEntry('wing', 'building_division', $wingPage, ['address' => ['street_address' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('wing')->andReturn($wing);
    EntryFacade::shouldReceive('find')->with('mid')->andReturn($mid);
    EntryFacade::shouldReceive('find')->with('top')->andReturn($top);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($wing))
        ->toBe('500 Real Ave.');
});

it('ignores a non-string own street address', function (mixed $nonString) {
    $entry = makeFacilityEntry('x', 'building', null, ['address' => ['street_address' => $nonString]]);
    EntryFacade::shouldReceive('findOrFail')->with('x')->andReturn($entry);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($entry))->toBeNull();
})->with([
    'array' => fn () => ['123 Main St.'],
    'number' => fn () => 123,
]);

/*
 * resolveCity (UAMS-Web/uams-statamic-archive#1225). No facility blueprint gates a city behind a toggle, so this walk has
 * no equivalent of the parking-division `streetaddress_query` case -- which is the one way
 * the two resolvers differ and therefore the one worth pinning.
 */

it('returns a building entry own city', function () {
    $building = makeFacilityEntry('b1', 'building', null, ['address' => ['city' => 'Little Rock']]);

    expect((new FacilityInheritedAddressService)->resolveCity($building))->toBe('Little Rock');
});

it('inherits the parent building city for a wing, which carries none', function () {
    $building = makeFacilityEntry('bldg1', 'building', null, ['address' => ['city' => 'Little Rock']]);
    $wingPage = makePage('bldg1');
    $wing = makeFacilityEntry('wing1', 'building_division', $wingPage, ['address' => ['city' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('wing1')->andReturn($wing);
    EntryFacade::shouldReceive('find')->with('bldg1')->andReturn($building);

    expect((new FacilityInheritedAddressService)->resolveCity($wing))->toBe('Little Rock');
});

it('inherits a parking division city regardless of its street-address toggle', function () {
    // The street address is gated behind `streetaddress_query`; the city is not, because a
    // parking division carries no city field at all. Asserted with the toggle ON, which is
    // the arm that would fail if the city walk copied the address walk wholesale.
    $facility = makeFacilityEntry('fac1', 'parking_facility', null, ['address' => ['city' => 'Fort Smith']]);
    $parkingPage = makePage('fac1');
    $parking = makeFacilityEntry('pk1', 'parking_division', $parkingPage, [
        'streetaddress_query' => true,
        'address' => ['city' => null],
    ]);

    EntryFacade::shouldReceive('findOrFail')->with('pk1')->andReturn($parking);
    EntryFacade::shouldReceive('find')->with('fac1')->andReturn($facility);

    expect((new FacilityInheritedAddressService)->resolveCity($parking))->toBe('Fort Smith');
});

it('returns null when no ancestor provides a city', function () {
    $wing = makeFacilityEntry('wing1', 'building_division', null, ['address' => ['city' => null]]);

    // The ancestor walk resolves the entry itself through findOrFail before climbing; with
    // no parent page there is nothing above it.
    EntryFacade::shouldReceive('findOrFail')->with('wing1')->andReturn($wing);

    expect((new FacilityInheritedAddressService)->resolveCity($wing))->toBeNull();
});

it('ignores a blank city rather than returning whitespace', function () {
    $building = makeFacilityEntry('b1', 'building', null, ['address' => ['city' => '   ']]);

    // Whitespace is not a provided city, so the walk proceeds and finds no ancestor.
    EntryFacade::shouldReceive('findOrFail')->with('b1')->andReturn($building);

    expect((new FacilityInheritedAddressService)->resolveCity($building))->toBeNull();
});

it('keeps walking past an ancestor that vanishes between the ancestor walk and its load', function () {
    // AncestorIds loads `mid` while building the id list, and the entry is gone by
    // the time the resolver loads it. The resolver skips it and still reaches `top`, rather
    // than ending the walk at the first ancestor it cannot load.
    $top = makeFacilityEntry('top', 'building', null, ['address' => ['street_address' => '700 Far Ancestor Rd.']]);
    $midPage = makePage('top');
    $mid = makeFacilityEntry('mid', 'building_division', $midPage, ['address' => ['street_address' => null]]);
    $wingPage = makePage('mid');
    $wing = makeFacilityEntry('wing', 'building_division', $wingPage, ['address' => ['street_address' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('wing')->andReturn($wing);
    EntryFacade::shouldReceive('find')->with('mid')->andReturn($mid, null);
    EntryFacade::shouldReceive('find')->with('top')->andReturn($top);

    expect((new FacilityInheritedAddressService)->resolveStreetAddress($wing))
        ->toBe('700 Far Ancestor Rd.');
});

/*
 * resolveState and resolvePostalCode (UAMS-Web/uams-statamic-archive#2389). Both are ungated,
 * like the city. The mocks answer only the handle each resolver should read, so a resolver
 * reading the wrong handle fails on the unexpected `get()` call.
 */

it('returns an entry own state and inherits a wing state from its building', function () {
    $building = makeFacilityEntry('bldg1', 'building', null, ['address' => ['state_province_region' => 'AR']]);
    $wingPage = makePage('bldg1');
    $wing = makeFacilityEntry('wing1', 'building_division', $wingPage, ['address' => ['state_province_region' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('wing1')->andReturn($wing);
    EntryFacade::shouldReceive('find')->with('bldg1')->andReturn($building);

    $service = new FacilityInheritedAddressService;

    expect($service->resolveState($building))->toBe('AR')
        ->and($service->resolveState($wing))->toBe('AR');
});

it('returns null for a blank state with nothing to inherit', function () {
    $building = makeFacilityEntry('b1', 'building', null, ['address' => ['state_province_region' => '  ']]);

    EntryFacade::shouldReceive('findOrFail')->with('b1')->andReturn($building);

    expect((new FacilityInheritedAddressService)->resolveState($building))->toBeNull();
});

it('returns an entry own postal code from `zip` and inherits a wing postal code from its building', function () {
    $building = makeFacilityEntry('bldg1', 'building', null, ['address' => ['postal_code' => '72205']]);
    $wingPage = makePage('bldg1');
    $wing = makeFacilityEntry('wing1', 'building_division', $wingPage, ['address' => ['postal_code' => null]]);

    EntryFacade::shouldReceive('findOrFail')->with('wing1')->andReturn($wing);
    EntryFacade::shouldReceive('find')->with('bldg1')->andReturn($building);

    $service = new FacilityInheritedAddressService;

    expect($service->resolvePostalCode($building))->toBe('72205')
        ->and($service->resolvePostalCode($wing))->toBe('72205');
});

it('returns null for a blank postal code with nothing to inherit', function () {
    $building = makeFacilityEntry('b1', 'building', null, ['address' => ['postal_code' => '']]);

    EntryFacade::shouldReceive('findOrFail')->with('b1')->andReturn($building);

    expect((new FacilityInheritedAddressService)->resolvePostalCode($building))->toBeNull();
});

/**
 * Build a facility entry mock with an id, blueprint handle, structural parent
 * page, and stored field values keyed by handle.
 *
 * @param  array<string, mixed>  $gets  Stored values keyed by field handle
 */
function makeFacilityEntry(
    string $id,
    string $blueprintHandle,
    ?object $parentPage,
    array $gets
): Entry&MockInterface {
    $blueprint = Mockery::mock(Blueprint::class);
    $blueprint->shouldReceive('handle')->andReturn($blueprintHandle);

    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('id')->andReturn($id);
    $entry->shouldReceive('blueprint')->andReturn($blueprint);
    $entry->shouldReceive('parent')->andReturn($parentPage);

    foreach ($gets as $handle => $value) {
        $entry->shouldReceive('get')->with($handle)->andReturn($value);
    }

    return $entry;
}

/**
 * Build a structure page mock that answers id() with the given entry id.
 */
function makePage(string $id): MockInterface
{
    $page = Mockery::mock();
    $page->shouldReceive('id')->andReturn($id);

    return $page;
}
