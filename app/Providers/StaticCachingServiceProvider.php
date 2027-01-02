<?php

declare(strict_types=1);

namespace App\Providers;

use App\StaticCaching\SlashlessApplicationCacher;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\ServiceProvider;
use Statamic\StaticCaching\StaticCacheManager;

class StaticCachingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The application cacher, with the address of a page named without the
        // trailing slash its visitors use (#2861).
        $staticCache = $this->app->make(StaticCacheManager::class);
        $staticCache->extend('application', function ($app, array $config) use ($staticCache): SlashlessApplicationCacher {
            $store = $staticCache->cacheStore();
            \assert($store instanceof CacheRepository);

            return new SlashlessApplicationCacher($store, $config);
        });
    }
}
