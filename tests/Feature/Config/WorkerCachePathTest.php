<?php

declare(strict_types=1);

use Illuminate\Support\Env;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The per-worker file cache path in `config/cache.php` (UAMS-Web/uams-statamic-archive#1136, UAMS-Web/uams-statamic-archive#1985).
 *
 * Under paratest each worker gets its own cache directory, because Statamic's Stache
 * index lives in this store and a shared directory lets one worker's reset delete
 * another's index mid-test. The directory used to be keyed on the bare `TEST_TOKEN`,
 * which is the worker INDEX, 1..N, so two concurrent bands in one checkout shared
 * `data/1`, `data/2` and so on. Measured on Windows 11 before this change: five pairs
 * of concurrent `--parallel --exclude-group=serial` bands over `tests/Feature/Scopes`
 * failed in nine of ten bands with `UnexpectedValueException` from `FilesystemIterator`
 * on `cache/data/<n>\stache\...`. The path now ends in the worker's process id as well.
 *
 * Serial runs and production have no `TEST_TOKEN`, and keep the shared default of their
 * environment. The test environment's default is not the one local runs and production
 * use (UAMS-Web/uams-statamic#408): the Stache records absolute paths in this store, so
 * sharing it hands a local run the paths of the test content mirror.
 *
 * @command  php artisan test --compact tests/Feature/Config/WorkerCachePathTest.php
 */

/**
 * Evaluate config/cache.php under a controlled TEST_TOKEN and environment, and return its stores.
 *
 * The ambient token is absent in a serial run and present under --parallel, so it
 * cannot exercise both branches. This re-reads the config file with the token forced.
 *
 * @param  string|null  $token  The token to expose, or null to unset it.
 * @param  string  $environment  The value of `APP_ENV` while the file is read.
 * @return array{file: array{path: string}, kept: array{driver: string, path: string}} The stores.
 */
function cacheStoresWithToken(?string $token, string $environment = 'testing'): array
{
    $restore = getenv('TEST_TOKEN');
    $restoreEnv = $_ENV['TEST_TOKEN'] ?? null;

    $applyVariable = static function (string $name, ?string $value): void {
        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);

            return;
        }

        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name.'='.$value);
    };

    $applyVariable('TEST_TOKEN', $token);
    $applyVariable('APP_ENV', $environment);

    try {
        /** @var array{stores: array{file: array{path: string}, kept: array{driver: string, path: string}}} $config */
        $config = require config_path('cache.php');
    } finally {
        $applyVariable('TEST_TOKEN', is_string($restoreEnv) ? $restoreEnv : (is_string($restore) && $restore !== '' ? $restore : null));
        $applyVariable('APP_ENV', 'testing');
    }

    return $config['stores'];
}

/**
 * The file store's path under a controlled TEST_TOKEN and environment.
 *
 * @param  string|null  $token  The token to expose, or null to unset it.
 * @param  string  $environment  The value of `APP_ENV` while the file is read.
 * @return string The resolved path, with separators normalized.
 */
function workerCachePathWithToken(?string $token, string $environment = 'testing'): string
{
    return str_replace('\\', '/', cacheStoresWithToken($token, $environment)['file']['path']);
}

it('keys a worker cache on its token and its process id', function (): void {
    // The pid is what keeps the same-numbered worker of a second concurrent band off
    // this path. Reverting to the bare token turns this red.
    expect(workerCachePathWithToken('7'))->toEndWith('/framework/testing/cache/data/7-'.getmypid());
});

it('keeps the shared cache directory when no worker token is set', function (): void {
    // Production and serial runs are a single process, and `test:seed-stache` warms
    // this shared directory.
    expect(workerCachePathWithToken(null))->toEndWith('/framework/testing/cache/data');
});

it('gives the test environment a cache root no other environment uses', function (string $environment): void {
    $outside = workerCachePathWithToken(null, $environment).'/';
    $testing = workerCachePathWithToken(null).'/';

    // A run outside the tests must not read an index built from the content mirror,
    // so neither root may sit inside the other.
    expect($outside)->toEndWith('/storage/framework/cache/data/')
        ->and(str_starts_with($outside, $testing))->toBeFalse()
        ->and(str_starts_with($testing, $outside))->toBeFalse();
})->with(['local', 'production']);

it('keeps fetched results in a folder that clearing the default cache leaves alone', function (string $environment): void {
    // `cache:clear` empties every folder inside the file store's own (#2585)
    $kept = cacheStoresWithToken(null, $environment)['kept'];
    $path = str_replace('\\', '/', $kept['path']).'/';

    expect($kept['driver'])->toBe('file')
        ->and($path)->toEndWith('/storage/framework/cache/kept/')
        ->and(str_starts_with($path, workerCachePathWithToken(null, $environment).'/'))->toBeFalse();
})->with(['local', 'production']);

it('keeps fetched results in memory under test', function (): void {
    expect(cacheStoresWithToken('7')['kept']['driver'])->toBe('array')
        ->and(cacheStoresWithToken(null)['kept']['driver'])->toBe('array');
});

it('wires that path through to the running application', function (): void {
    /** @var string|null $token */
    $token = Env::get('TEST_TOKEN');

    /** @var string $path */
    $path = config('cache.stores.file.path');

    $expected = is_string($token) && $token !== ''
        ? '/framework/testing/cache/data/'.$token.'-'.getmypid()
        : '/framework/testing/cache/data';

    expect(str_replace('\\', '/', $path))->toEndWith($expected);
});
