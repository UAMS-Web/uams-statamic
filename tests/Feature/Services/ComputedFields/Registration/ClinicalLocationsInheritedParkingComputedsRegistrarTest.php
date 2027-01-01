<?php

declare(strict_types=1);

use Statamic\Facades\Collection;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The parking computeds of `clinical_locations` and `points_of_interest`, as the site has them
 * once it boots. `uams-web/aether-campus` registers the second collection's
 * (UAMS-Web/uams-statamic#1613) and `uams-web/aether-clinical` the first one's
 * (UAMS-Web/uams-statamic#1612). Each add-on tests the values its computeds answer.
 *
 * @command  php artisan test --compact tests/Feature/Services/ComputedFields/Registration/ClinicalLocationsInheritedParkingComputedsRegistrarTest.php
 */
it('exposes each parking computed once the app boots', function (string $collection, string $handle): void {
    expect(Collection::getComputedCallbacks($collection)->has($handle))->toBeTrue();
})->with(['clinical_locations', 'points_of_interest'])->with([
    'resolved_parking_facility',
    'resolved_parking_facility_name',
    'resolved_parking_instructions',
    'resolved_directions_from_parking',
    'resolved_parking_free',
    'resolved_parking_validated',
]);

it("exposes the parking area's map on clinical_locations once the app boots", function (): void {
    expect(Collection::getComputedCallbacks('clinical_locations')->has('resolved_parking_map'))->toBeTrue();
});
