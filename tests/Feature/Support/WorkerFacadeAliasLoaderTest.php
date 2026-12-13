<?php

declare(strict_types=1);

use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkerFacadeAliasLoader;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The per-worker real-time facade directory (UAMS-Web/uams-statamic#2059).
 *
 * Laravel writes real-time facades to one `storage/framework/cache/facade-<sha1>.php`
 * that every paratest worker shares, and on Windows the worker that loses the race to
 * `rename()` onto it throws `Access is denied`. These cases pin that a worker writes to
 * its own directory, that a serial run keeps Laravel's path, and that installing the
 * loader leaves exactly one alias loader on the autoloader stack.
 *
 * @command  php artisan test --compact tests/Feature/Support/WorkerFacadeAliasLoaderTest.php
 */

/**
 * Run a callback with `TEST_TOKEN` set to a value, or unset, and restore it afterwards.
 *
 * @template TResult
 *
 * @param  string|null  $token  The token to expose, or null to unset it.
 * @param  Closure(): TResult  $callback  The code to run.
 * @return TResult What the callback returned.
 */
function withWorkerFacadeToken(?string $token, Closure $callback): mixed
{
    $server = $_SERVER['TEST_TOKEN'] ?? null;
    $env = $_ENV['TEST_TOKEN'] ?? null;
    $process = getenv('TEST_TOKEN');

    $set = static function (?string $value): void {
        if ($value === null) {
            unset($_SERVER['TEST_TOKEN'], $_ENV['TEST_TOKEN']);
            putenv('TEST_TOKEN');

            return;
        }

        $_SERVER['TEST_TOKEN'] = $_ENV['TEST_TOKEN'] = $value;
        putenv('TEST_TOKEN='.$value);
    };

    $set($token);

    try {
        return $callback();
    } finally {
        $set(null);

        if ($server !== null) {
            $_SERVER['TEST_TOKEN'] = $server;
        }

        if ($env !== null) {
            $_ENV['TEST_TOKEN'] = $env;
        }

        if ($process !== false) {
            putenv('TEST_TOKEN='.$process);
        }
    }
}

/**
 * The alias loaders on the autoloader stack.
 *
 * @return list<AliasLoader>
 */
function registeredAliasLoaders(): array
{
    $loaders = [];

    foreach (spl_autoload_functions() as $function) {
        $boundTo = $function instanceof Closure ? (new ReflectionFunction($function))->getClosureThis() : (is_array($function) ? $function[0] : null);

        if ($boundTo instanceof AliasLoader) {
            $loaders[] = $boundTo;
        }
    }

    return $loaders;
}

// First in the file, so no case here has called install() yet in this process: only the
// app boot in tests/CreatesApplication.php can have made the worker loader the alias loader.
it('has the app boot install the worker loader under a parallel worker', function (): void {
    if (WorkerFacadeAliasLoader::workerDirectory() === null) {
        $this->markTestSkipped('A serial run has no TEST_TOKEN, so the boot keeps the shared facade path by design.');
    }

    expect(AliasLoader::getInstance())->toBeInstanceOf(WorkerFacadeAliasLoader::class)
        ->and(registeredAliasLoaders())->toHaveCount(1);
})->coversNothing();

it('writes a worker facade under the worker directory, not the shared cache path', function (): void {
    $probe = 'facade-probe-'.uniqid();

    $path = withWorkerFacadeToken($probe, function () use ($probe): string {
        WorkerFacadeAliasLoader::install($probe);

        $loader = AliasLoader::getInstance();
        $method = new ReflectionMethod($loader, 'ensureFacadeExists');

        return mustBeString($method->invoke($loader, 'Facades\Tests\Support\CachedSites'), 'the facade path');
    });

    $normalized = str_replace('\\', '/', $path);

    try {
        expect($normalized)
            ->toStartWith(str_replace('\\', '/', storage_path()).'/')
            ->toEndWith('/framework/testing/facades/'.$probe.'-'.getmypid().'/facade-'.sha1('Facades\Tests\Support\CachedSites').'.php')
            ->not->toContain('/framework/cache/')
            ->and(is_file($path))->toBeTrue()
            ->and((string) file_get_contents($path))->toContain('class CachedSites extends Facade');
    } finally {
        File::deleteDirectory(dirname($path));
    }
})->coversNothing();

it('keeps no worker directory in a serial run', function (): void {
    expect(withWorkerFacadeToken(null, fn (): ?string => WorkerFacadeAliasLoader::workerDirectory()))->toBeNull()
        ->and(str_replace('\\', '/', (string) withWorkerFacadeToken('7', fn (): ?string => WorkerFacadeAliasLoader::workerDirectory())))
        ->toBe(str_replace('\\', '/', storage_path()).'/framework/testing/facades/7-'.getmypid());
})->coversNothing();

it('leaves one alias loader on the autoloader stack, and it is the worker loader', function (): void {
    WorkerFacadeAliasLoader::install('facade-probe');
    WorkerFacadeAliasLoader::install('facade-probe');

    $loaders = registeredAliasLoaders();

    expect($loaders)->toHaveCount(1)
        ->and($loaders[0])->toBeInstanceOf(WorkerFacadeAliasLoader::class)
        ->and(AliasLoader::getInstance())->toBe($loaders[0])
        ->and(AliasLoader::getInstance()->getAliases())->toHaveKey('Statamic');
})->coversNothing();

it('installs nothing without a token', function (): void {
    $before = AliasLoader::getInstance();

    withWorkerFacadeToken(null, fn () => WorkerFacadeAliasLoader::install());

    expect(AliasLoader::getInstance())->toBe($before);
})->coversNothing();
