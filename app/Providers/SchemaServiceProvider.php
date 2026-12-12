<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\ShareHomepageCache;
use App\Services\OnetWebServices\OnetOccupationOverviewService;
use App\Support\SchemaAssetPathIndex;
use Illuminate\Support\ServiceProvider;
use Statamic\StaticCaching\Middleware\Cache;
use UAMSWeb\Aether\Schema\Contracts\AssetPathIndex;
use UAMSWeb\Aether\Schema\Contracts\OccupationOverview;

/**
 * Connects Aether Schema to the site's services and preserves shared homepage caching.
 */
class SchemaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AssetPathIndex::class, SchemaAssetPathIndex::class);
        $this->app->singleton(OccupationOverview::class, OnetOccupationOverviewService::class);
        $this->app->bind(Cache::class, ShareHomepageCache::class);
    }
}
