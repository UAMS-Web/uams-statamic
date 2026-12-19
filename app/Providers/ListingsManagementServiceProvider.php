<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\ListingsManagement\ClinicalProviderEligibility;
use App\Support\ListingsManagement\ClinicSpecialHoursSource;
use App\Support\ListingsManagement\OrganizationEntryScope;
use Illuminate\Support\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Listings\ProviderEligibility;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SpecialHoursSource;

/**
 * Bind UAMS organization access, provider eligibility, and clinic closures for the listings add-on.
 */
final class ListingsManagementServiceProvider extends ServiceProvider
{
    /**
     * Supply the site rules used by review intake and listing sync.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->bind(EntryScope::class, OrganizationEntryScope::class);
        $this->app->bind(ProviderEligibility::class, ClinicalProviderEligibility::class);
        $this->app->bind(SpecialHoursSource::class, ClinicSpecialHoursSource::class);
    }
}
