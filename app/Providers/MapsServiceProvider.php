<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Http\OutboundUrlEgressGuard;
use Illuminate\Support\ServiceProvider;
use UAMSWeb\Aether\Fieldtypes\Contracts\EgressGuard;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: RemoveMethodCall
/**
 * Registers container bindings for map / GPS features.
 *
 * The GPS picker's address search is served by the shared fieldtype add-on at the Control Panel
 * route `gps/nominatim-search`; this provider binds the egress guard that endpoint fetches through
 * to the site's {@see OutboundUrlEgressGuard}. The coordinate-to-region map it used to memoize
 * is `aether-clinical`'s now, which binds it itself (#2027).
 */
class MapsServiceProvider extends ServiceProvider
{
    /**
     * Register container bindings.
     */
    #[\Override]
    public function register(): void
    {
        // Route the add-on's address-search fetch through the site's SSRF guard.
        // The add-on offers its own guard with `bindIf`, so this binding wins
        // whichever provider registers first.
        $this->app->bind(EgressGuard::class, OutboundUrlEgressGuard::class);
    }
}
