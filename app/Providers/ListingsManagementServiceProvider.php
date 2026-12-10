<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\ListingsManagement\OrganizationEntryScope;
use Illuminate\Support\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;

/**
 * The site's side of `uams-web/aether-listings-management` (#1936).
 *
 * The add-on shows no reviews or statistics to an ordinary user until the site binds its
 * `EntryScope`; this provider binds it to the organization rules.
 */
final class ListingsManagementServiceProvider extends ServiceProvider
{
    /**
     * Bind the add-on's contract.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->bind(EntryScope::class, OrganizationEntryScope::class);
    }
}
