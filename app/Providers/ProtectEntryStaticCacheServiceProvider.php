<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\MarkProtectedEntryUncacheable;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Statamic\Statamic;

/**
 * Registers the middleware that keeps gated entries out of the static cache.
 */
class ProtectEntryStaticCacheServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Statamic::booted(function (): void {
            // Statamic has added its cache middleware before these callbacks run, so
            // this lands inside it and sets the headers before the cache stores the page.
            $this->app->make(Router::class)->pushMiddlewareToGroup(
                'statamic.web',
                MarkProtectedEntryUncacheable::class
            );
        });
    }
}
