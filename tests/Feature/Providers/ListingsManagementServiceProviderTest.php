<?php

declare(strict_types=1);

use App\Providers\ListingsManagementServiceProvider;
use App\Support\ListingsManagement\ClinicalProviderEligibility;
use App\Support\ListingsManagement\ClinicSpecialHoursSource;
use App\Support\ListingsManagement\OrganizationEntryScope;
use Tests\TestCase;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ProviderEligibility;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SpecialHoursSource;

/**
 * The listings add-on's three contracts resolve to the site's own rules (UAMS-Web/uams-statamic#2159).
 */
uses(TestCase::class);

covers(ListingsManagementServiceProvider::class);

/**
 * @param  class-string  $contract  The add-on contract
 * @param  class-string  $concrete  The exact site class it must resolve to
 */
it('binds each listings contract to the site rule', function (string $contract, string $concrete): void {
    expect(get_debug_type(app($contract)))->toBe($concrete);
})->with([
    'entry scope' => [EntryScope::class, OrganizationEntryScope::class],
    'provider eligibility' => [ProviderEligibility::class, ClinicalProviderEligibility::class],
    'special hours' => [SpecialHoursSource::class, ClinicSpecialHoursSource::class],
]);
