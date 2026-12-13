<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\AliasLoader;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;

/**
 * A test-only {@see AliasLoader} that writes real-time facade classes to a directory of
 * the paratest worker's own (UAMS-Web/uams-statamic#2059).
 *
 * Laravel writes each real-time facade (`Facades\Some\Class`) to
 * `storage/framework/cache/facade-<sha1>.php` the first time it is loaded, through a temp
 * file and `rename()`. Every worker in a band shares that path. On Windows a `rename()`
 * onto a file another process holds open fails with `Access is denied` rather than
 * replacing it, so the worker that loses the race throws and its request answers 500.
 * Seen on a `windows-latest` shard of PR #2055, from `Statamic\Fields\Fields::validator()`.
 *
 * Under `TEST_TOKEN` this loader writes to
 * `storage/framework/testing/facades/<TEST_TOKEN>-<pid>` instead, the same segment the
 * per-worker file cache uses, so no two workers write one file. A serial run has no
 * token and keeps Laravel's shared path. The worker's directory is removed at exit.
 */
class WorkerFacadeAliasLoader extends AliasLoader
{
    /**
     * Whether this process has registered the exit cleanup for its facade directory.
     */
    private static bool $cleanupRegistered = false;

    /**
     * Make an instance of this class the alias loader, keeping the aliases and the place
     * on the autoloader stack of any loader an earlier boot in this process registered.
     *
     * A no-op without `TEST_TOKEN`, and when this class is already the loader.
     *
     * @param  string|null  $token  The worker's token; read from the environment when null.
     */
    public static function install(?string $token = null): void
    {
        $token ??= self::environment('TEST_TOKEN');

        if ($token === null) {
            return;
        }

        $instance = new ReflectionProperty(AliasLoader::class, 'instance');
        $current = $instance->getValue();

        if ($current instanceof self) {
            return;
        }

        /** @var self $loader */
        $loader = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $loader->setAliases($current instanceof AliasLoader ? $current->getAliases() : []);

        // An earlier boot's loader stays on the autoloader stack, where it would keep
        // answering `Facades\` aliases from the shared path; take it off first.
        if ($current instanceof AliasLoader && $current->isRegistered()) {
            foreach (self::stackEntriesOf($current) as $autoloader) {
                spl_autoload_unregister($autoloader);
            }

            $loader->register();
        }

        AliasLoader::setInstance($loader);
    }

    /**
     * The autoloader stack entries that call a loader's `load()`.
     *
     * Laravel registers `$this->load(...)`, a closure bound to the loader, so an entry is
     * matched by the object it is bound to, and the `[$loader, 'load']` form is matched too.
     *
     * @param  AliasLoader  $loader  The loader to look for.
     * @return list<callable>
     */
    public static function stackEntriesOf(AliasLoader $loader): array
    {
        $matches = [];

        foreach (spl_autoload_functions() as $autoloader) {
            $boundTo = match (true) {
                $autoloader instanceof Closure => (new ReflectionFunction($autoloader))->getClosureThis(),
                \is_array($autoloader) => $autoloader[0],
                default => null,
            };

            if ($boundTo === $loader) {
                $matches[] = $autoloader;
            }
        }

        return $matches;
    }

    /**
     * The directory this worker writes its facade classes to, or null in a serial run.
     */
    public static function workerDirectory(): ?string
    {
        if (self::environment('TEST_TOKEN') === null) {
            return null;
        }

        return storage_path('framework/testing/facades/'.self::environment('TEST_TOKEN').'-'.getmypid());
    }

    /**
     * Write the facade class for an alias to this worker's directory, once.
     *
     * @param  string  $alias  The `Facades\` alias being loaded.
     * @return string The path of the facade class file.
     */
    protected function ensureFacadeExists($alias)
    {
        $directory = self::workerDirectory();

        if ($directory === null) {
            return parent::ensureFacadeExists($alias);
        }

        $path = $directory.'/facade-'.sha1($alias).'.php';

        if (is_file($path)) {
            return $path;
        }

        $files = new Filesystem;
        $files->ensureDirectoryExists($directory);
        self::registerCleanup($directory);

        $stub = (string) file_get_contents(\dirname((string) (new ReflectionClass(AliasLoader::class))->getFileName()).'/stubs/facade.stub');
        $files->put($path, $this->formatFacadeStub($alias, $stub));

        return $path;
    }

    /**
     * A non-empty environment variable of this process, or null when it is unset or empty.
     *
     * @param  string  $name  The variable's name.
     */
    private static function environment(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return \is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Remove the worker's facade directory when the process exits.
     *
     * @param  string  $directory  The worker's facade directory.
     */
    private static function registerCleanup(string $directory): void
    {
        if (self::$cleanupRegistered) {
            return;
        }

        self::$cleanupRegistered = true;

        register_shutdown_function(static function () use ($directory): void {
            (new Filesystem)->deleteDirectory($directory);
        });
    }
}
