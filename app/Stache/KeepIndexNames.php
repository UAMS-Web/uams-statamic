<?php

declare(strict_types=1);

namespace App\Stache;

use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Cache;
use Statamic\Facades\Stache;
use Statamic\Stache\Stores\AggregateStore;
use Statamic\Stache\Stores\Store;

/**
 * Keeps the names of the Stache indexes the site uses when `cache:clear` runs.
 *
 * Statamic builds an index of a field the first time a query needs it, and records the field's name, so that
 * `statamic:stache:warm` can build the same indexes later. `cache:clear` removes those names with everything else.
 * The warm that follows it in a deploy then builds almost nothing, and the first visitors wait for each index, which
 * takes minutes on a page that lists people (#2766).
 *
 * Only the names are put back. The indexes themselves stay cleared, so each one is built again from the content and
 * the code of the new release, and a changed field cannot leave an old value behind.
 *
 * One instance serves both events, since it holds the names from one to the other.
 */
#[Singleton]
class KeepIndexNames
{
    /**
     * The names each store used, by the cache key that holds them.
     *
     * @var array<string, array<int, mixed>>
     */
    private array $names = [];

    /**
     * Read the names before the cache is cleared.
     *
     * @param  string|null  $cacheStore  The cache store being cleared, or null for the default one
     */
    public function remember(?string $cacheStore = null): void
    {
        $this->names = [];

        // Another cache store holds none of the names
        if (! $this->holdsTheStache($cacheStore)) {
            return;
        }

        foreach ($this->stores() as $store) {
            $key = "stache::indexes::{$store->key()}::_indexes";
            $names = Stache::cacheStore()->get($key);

            if (is_array($names) && $names !== []) {
                $this->names[$key] = array_values($names);
            }
        }
    }

    /**
     * Put the names back once the cache is cleared.
     */
    public function restore(): void
    {
        foreach ($this->names as $key => $names) {
            // Keep a name that a visit added since the cache was cleared
            $added = Stache::cacheStore()->get($key);

            $kept = collect($names)->merge(is_array($added) ? $added : [])->unique()->values()->all();

            Stache::cacheStore()->forever($key, $kept);
        }

        $this->names = [];
    }

    /**
     * Whether a cache store is the one the Stache uses.
     *
     * @param  string|null  $cacheStore  The cache store, or null for the default one
     */
    private function holdsTheStache(?string $cacheStore): bool
    {
        $default = Cache::getDefaultDriver();

        return ($cacheStore ?? $default) === (config('statamic.stache.cache_store') ?? $default);
    }

    /**
     * Every store that records names: each collection, taxonomy and asset container has its own.
     *
     * @return array<int, Store>
     */
    private function stores(): array
    {
        $stores = [];

        /** @var Store $store */
        foreach (Stache::stores() as $store) {
            if ($store instanceof AggregateStore) {
                /** @var iterable<Store> $children */
                $children = $store->discoverStores();
                $stores = [...$stores, ...$children];
            } else {
                $stores[] = $store;
            }
        }

        return array_values($stores);
    }
}
