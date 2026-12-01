<?php

declare(strict_types=1);

use App\Services\ComputedFields\Registration\ClinicalLocationsInheritedParkingComputedsRegistrar;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Fields\Blueprint;
use Tests\TestCase;
use UAMSWeb\Aether\Campus\Services\FacilityInheritedParkingService;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(ClinicalLocationsInheritedParkingComputedsRegistrar::class);

/**
 * The `clinical_locations` half of the parking computeds, which the site kept when the
 * `facilities` half moved to `uams-web/aether-campus` (UAMS-Web/uams-statamic#1613).
 *
 * @covers \App\Services\ComputedFields\Registration\ClinicalLocationsInheritedParkingComputedsRegistrar
 *
 * @command  php artisan test --compact tests/Feature/Services/ComputedFields/Registration/ClinicalLocationsInheritedParkingComputedsRegistrarTest.php
 */

/**
 * The six parking computed handles shared by `facilities` and `clinical_locations`.
 *
 * @return list<string>
 */
function clinicalLocationParkingHandles(): array
{
    return [
        'resolved_parking_facility',
        'resolved_parking_facility_name',
        'resolved_parking_instructions',
        'resolved_directions_from_parking',
        'resolved_parking_free',
        'resolved_parking_validated',
    ];
}

/**
 * Build a parking entry mock with an id, blueprint handle, and stored values.
 *
 * @param  array<string, mixed>  $gets  Stored values keyed by field handle
 */
function clinicalLocationParkingEntry(
    string $id,
    string $blueprintHandle,
    array $gets
): MockInterface {
    $blueprint = Mockery::mock(Blueprint::class);
    $blueprint->shouldReceive('handle')->andReturn($blueprintHandle);

    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('id')->andReturn($id);
    $entry->shouldReceive('blueprint')->andReturn($blueprint);
    $entry->shouldReceive('parent')->andReturn(null);

    foreach ($gets as $handle => $value) {
        $entry->shouldReceive('get')->with($handle)->andReturn($value);
    }

    return $entry;
}

it('exposes the six parking computeds on clinical_locations and facilities once the app boots', function (): void {
    // The site registers clinical_locations and the add-on registers facilities
    foreach (['clinical_locations', 'facilities'] as $collection) {
        $callbacks = Collection::getComputedCallbacks($collection);

        foreach (clinicalLocationParkingHandles() as $handle) {
            expect($callbacks->has($handle))->toBeTrue(
                "{$collection} should register the {$handle} computed field"
            );
        }
    }
});

it('registers the six parking computeds on clinical_locations only', function (): void {
    $registrar = new ClinicalLocationsInheritedParkingComputedsRegistrar(new FacilityInheritedParkingService);

    // Capture every registration keyed by "collection|handle"
    $captured = [];
    Collection::shouldReceive('computed')->andReturnUsing(
        function (string $collection, string $handle, callable $callback) use (&$captured): void {
            $captured["{$collection}|{$handle}"] = $callback;
        }
    );

    $registrar->register();

    foreach (clinicalLocationParkingHandles() as $handle) {
        expect($captured)->toHaveKey("clinical_locations|{$handle}");
    }

    expect(count($captured))->toBe(6);
});

it('wires each parking computed through the service and ignores the stored value', function (): void {
    $registrar = new ClinicalLocationsInheritedParkingComputedsRegistrar(new FacilityInheritedParkingService);

    $captured = [];
    Collection::shouldReceive('computed')->andReturnUsing(
        function (string $collection, string $handle, callable $callback) use (&$captured): void {
            $captured[$handle] = $callback;
        }
    );

    $registrar->register();

    // An entry whose own parking entity resolves drives all six values through the service
    $entity = clinicalLocationParkingEntry('pe', 'parking_facility', [
        'title' => 'Deck A',
        'parking_instructions' => 'Deck A, level 2',
        'directions_from_parking' => 'Left at the lobby',
        'parking_free_query' => true,
        'parking_validated_query' => false,
    ]);
    $building = clinicalLocationParkingEntry('b', 'building', [
        'parking_query' => true,
        'parking_facility' => 'pe',
        'parking_instructions_inherit_query' => null,
        'directions_from_parking_inherit_query' => null,
    ]);
    EntryFacade::shouldReceive('find')->with('pe')->andReturn($entity);

    expect(($captured['resolved_parking_facility'])($building, 'IGNORED'))->toBe('pe')
        ->and(($captured['resolved_parking_facility_name'])($building, 'IGNORED'))->toBe('Deck A')
        ->and(($captured['resolved_parking_instructions'])($building, 'IGNORED'))->toBe('Deck A, level 2')
        ->and(($captured['resolved_directions_from_parking'])($building, 'IGNORED'))->toBe('Left at the lobby')
        ->and(($captured['resolved_parking_free'])($building, 'IGNORED'))->toBeTrue()
        ->and(($captured['resolved_parking_validated'])($building, 'IGNORED'))->toBeFalse();

    // The facility callback must null-safe the id() lookup when no parking resolves
    $noParking = clinicalLocationParkingEntry('np', 'building', ['parking_query' => false]);
    expect(($captured['resolved_parking_facility'])($noParking, null))->toBeNull()
        ->and(($captured['resolved_parking_facility_name'])($noParking, null))->toBeNull();
});
