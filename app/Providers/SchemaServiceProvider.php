<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\ShareHomepageCache;
use App\Services\OnetWebServices\OnetOccupationOverviewService;
use App\Support\SchemaAssetPathIndex;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Statamic\Events\UrlInvalidated;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\Middleware\Cache;
use UAMSWeb\Aether\Schema\Contracts\AssetPathIndex;
use UAMSWeb\Aether\Schema\Contracts\OccupationOverview;

/**
 * Connects Aether Schema to the site's services and handles public page caching.
 */
class SchemaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AssetPathIndex::class, SchemaAssetPathIndex::class);
        $this->app->singleton(OccupationOverview::class, OnetOccupationOverviewService::class);
        $this->app->bind(Cache::class, ShareHomepageCache::class);
    }

    /**
     * Statamic saves the Health home URL without the slash used by visitors.
     */
    public function boot(): void
    {
        Event::listen(UrlInvalidated::class, static function (UrlInvalidated $event): void {
            $url = rtrim(Config::string('app.url'), '/').'/health';
            if ($event->url !== $url || Config::get('statamic.static_caching.strategy') !== 'half') {
                return;
            }

            app(Cacher::class)->invalidateUrl($url.'/');
        });
    }
}
