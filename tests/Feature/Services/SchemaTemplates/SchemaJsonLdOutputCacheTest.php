<?php

declare(strict_types=1);

use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Site;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaJsonLdOutputCache::class);

/**
 * Unit tests for JSON-LD output cache busting, last bump metadata, and cache key
 * material.
 *
 * Every mutant of the class is killed by this file alone, without
 * --covered-only (UAMS-Web/uams-statamic#320).
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaJsonLdOutputCacheTest.php
 */
it('yields no key for any id-less entity, so two cannot collide (#1909)', function (): void {
    Cache::flush();

    $cache = new SchemaJsonLdOutputCache;

    // Two distinct entities, both without a persisted id. Whatever object
    // hashes they happen to get — recycled or not — neither can be keyed, so
    // there is nothing for one to collide with in the other's slot.
    $first = Mockery::mock(EntryModel::class);
    $first->shouldReceive('id')->andReturn('');
    $first->shouldReceive('locale')->andReturn('default');

    $second = Mockery::mock(EntryModel::class);
    $second->shouldReceive('id')->andReturn('');
    $second->shouldReceive('locale')->andReturn('default');

    expect($cache->cacheKey($first, [], 's1', 'w1', null, null))->toBeNull();
    expect($cache->cacheKey($second, [], 's1', 'w1', null, null))->toBeNull();

    // Positive control: a real id still keys, so the fix declines the unsafe
    // case rather than disabling the cache outright.
    $identified = Mockery::mock(EntryModel::class);
    $identified->shouldReceive('id')->andReturn('entry-abc');
    $identified->shouldReceive('locale')->andReturn('default');

    expect($cache->cacheKey($identified, [], 's1', 'w1', null, null))
        ->toBeString()
        ->toContain('entry-abc');
});

/**
 * Build a mocked entry with a fixed id and locale.
 *
 * @param  mixed  $id  Value id() returns.
 * @param  mixed  $locale  Value locale() returns.
 */
function outputCacheEntry(mixed $id, mixed $locale = 'fr'): EntryModel
{
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn($id);
    $entry->shouldReceive('locale')->andReturn($locale);

    return $entry;
}

/**
 * The current site's handle and language as strings.
 *
 * @return array{handle: string, lang: string}
 */
function outputCacheSite(): array
{
    /** @var Statamic\Sites\Site $site */
    $site = Site::current();
    $handle = $site->handle();
    $lang = $site->lang();

    return [
        'handle' => \is_string($handle) ? $handle : '',
        'lang' => \is_string($lang) ? $lang : '',
    ];
}

/**
 * The fingerprint the class computes for a normalized override map.
 *
 * @param  array<string, string>  $normalized  Expected normalized slot strings.
 */
function outputCacheOverrideFingerprint(array $normalized): string
{
    return hash('xxh128', json_encode($normalized, JSON_THROW_ON_ERROR));
}

// ---
// remember(): serving without waiting for a rebuild (#1915)
// ---

/**
 * A compose closure that counts its calls and returns a numbered tag.
 *
 * @param  int  $calls  Call count, by reference.
 * @return Closure(): string
 */
function outputCacheCountingCompose(int &$calls): Closure
{
    return function () use (&$calls): string {
        $calls++;

        return '<script>'.$calls.'</script>';
    };
}

/**
 * Run the callbacks deferred until after the response, as the HTTP kernel does
 * once a response is sent, and clear them.
 */
function outputCacheRunAfterResponse(): void
{
    app(DeferredCallbackCollection::class)->invoke();
}

/**
 * How many callbacks are waiting to run after the response.
 */
function outputCacheDeferredCount(): int
{
    return count(app(DeferredCallbackCollection::class));
}

beforeEach(function (): void {
    Cache::flush();
    outputCacheRunAfterResponse();
    Config::set('schema_templates.json_ld_cache.rebuild_lock_seconds', 300);
});
