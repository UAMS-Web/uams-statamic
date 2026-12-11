<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\MarkIncompleteSchemaUncacheable;
use App\Http\Middleware\ShareHomepageCache;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Statamic\Statamic;
use Statamic\StaticCaching\Middleware\Cache;

/**
 * Registers the guard that keeps pages without current JSON-LD out of the static cache.
 */
class SchemaStaticCacheServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Cache::class, ShareHomepageCache::class);
    }

    public function boot(): void
    {
        Statamic::booted(function (): void {
            // Statamic has added its cache middleware before these callbacks run.
            // The guard must run inside it to set the header before the cache stores the page.
            $this->app->make(Router::class)->pushMiddlewareToGroup(
                'statamic.web',
                MarkIncompleteSchemaUncacheable::class
            );
        });
    }
}
