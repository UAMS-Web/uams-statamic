<?php

declare(strict_types=1);

namespace App\Services\ComputedFields\Registration;

use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use UAMSWeb\Aether\Campus\Contracts\ResolvesFacilityParking;

/**
 * Registers the own-or-inherited parking computeds on the `clinical_locations`
 * collection, exposing each location's effective parking entity and its name,
 * instructions, directions, and free/validated flags for templates and structured data.
 *
 * The `uams-web/aether-campus` add-on registers the same six computeds on `facilities`
 * only, and leaves `clinical_locations` to the site until a clinical add-on owns that
 * collection. The handles match the add-on's, so a template reading
 * `resolved_parking_instructions` does not need to know which collection it is looking at,
 * and the values resolve through the add-on's {@see ResolvesFacilityParking} binding, so
 * a location walks the same chain a facility does.
 */
final readonly class ClinicalLocationsInheritedParkingComputedsRegistrar
{
    /**
     * Collection whose entries inherit-with-override parking values here.
     */
    private const string COLLECTION = 'clinical_locations';

    /**
     * @param  ResolvesFacilityParking  $facilityInheritedParking  Resolves the own-or-inherited parking values.
     */
    public function __construct(
        private ResolvesFacilityParking $facilityInheritedParking
    ) {}

    /**
     * Register each effective-parking computed on `clinical_locations`.
     */
    public function register(): void
    {
        // Alias the injected service for the computed callbacks
        $service = $this->facilityInheritedParking;

        // Map each computed handle to the callback that resolves its value
        $computeds = [
            'resolved_parking_facility' => fn (Entry $entry, mixed $_stored): mixed => $service->resolveParkingFacility($entry)?->id(),
            'resolved_parking_facility_name' => fn (Entry $entry, mixed $_stored): ?string => $service->resolveParkingFacilityName($entry),
            'resolved_parking_instructions' => fn (Entry $entry, mixed $_stored): mixed => $service->resolveParkingInstructions($entry),
            'resolved_directions_from_parking' => fn (Entry $entry, mixed $_stored): mixed => $service->resolveDirectionsFromParking($entry),
            'resolved_parking_free' => fn (Entry $entry, mixed $_stored): ?bool => $service->resolveParkingFree($entry),
            'resolved_parking_validated' => fn (Entry $entry, mixed $_stored): ?bool => $service->resolveParkingValidated($entry),
        ];

        // Register every computed on the collection
        foreach ($computeds as $handle => $callback) {
            Collection::computed(
                self::COLLECTION,
                $handle,
                $callback
            );
        }
    }
}
