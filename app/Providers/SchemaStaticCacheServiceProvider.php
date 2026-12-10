<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\MarkIncompleteSchemaUncacheable;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Statamic\Statamic;

/**
 * Registers the guard that keeps pages without current JSON-LD out of the static cache.
 */
class SchemaStaticCacheServiceProvider extends ServiceProvider
{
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
