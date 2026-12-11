<?php

declare(strict_types=1);

namespace App\Services\GoogleBusinessProfile\Listings;

use Illuminate\Support\Facades\Cache;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;

/**
 * Preserve the Google create budget across jobs. The runner holds one shared write lock.
 */
final class CacheListingCreateQuota implements CreateQuotaStore
{
    public function pausedUntil(): int
    {
        $value = Cache::get('gbp-listings:create-pause');

        return is_numeric($value) ? (int) $value : 0;
    }

    public function pauseUntil(int $time): void
    {
        Cache::put('gbp-listings:create-pause', $time, max(1, $time - time()));
    }

    public function created(string $day): int
    {
        $value = Cache::get('gbp-listings:creates:'.$day);

        return is_numeric($value) ? (int) $value : 0;
    }

    public function recordCreate(string $day): void
    {
        $key = 'gbp-listings:creates:'.$day;
        Cache::add($key, 0, 172800);
        Cache::increment($key);
    }
}
