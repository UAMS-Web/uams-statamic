<?php

declare(strict_types=1);

/**
 * Keeps the Vite configs loadable by Vite's native config loader (#1742).
 *
 * Vite plans to make `configLoader: 'native'` the default in a future major
 * version. That loader runs a config as a plain ES module, so the CommonJS
 * globals `__dirname` and `__filename` are undefined there and the config stops
 * loading. Today Vite only warns, and a build that warns still passes, so
 * nothing else would catch a call creeping back in. `import.meta.dirname` and
 * `import.meta.filename` are the replacements.
 *
 * A pure file read, so it boots no framework.
 *
 * @command  php artisan test --compact tests/Feature/Config/ViteConfigNativeLoaderTest.php
 */

/**
 * Whether a config's source uses a CommonJS path global the native loader lacks.
 *
 * @param  string  $source  The config file's contents.
 */
function viteConfigUsesCommonJsPathGlobal(string $source): bool
{
    return preg_match('/\b__(?:dirname|filename)\b/', $source) === 1;
}

it('uses no CommonJS path global in any Vite config', function (string $config): void {
    $path = dirname(__DIR__, 3).'/'.$config;

    expect($path)->toBeFile()
        ->and(viteConfigUsesCommonJsPathGlobal((string) file_get_contents($path)))->toBeFalse();
})->with(['vite.config.js', 'vite-cp.config.js', 'vitest.config.js']);

it('tells a CommonJS path global from its ES module replacement', function (string $source, bool $expected): void {
    expect(viteConfigUsesCommonJsPathGlobal($source))->toBe($expected);
})->with([
    '__dirname' => ["path.resolve(__dirname, 'resources')", true],
    '__filename' => ['const self = __filename;', true],
    'import.meta.dirname' => ["path.resolve(import.meta.dirname, 'resources')", false],
    'import.meta.filename' => ['const self = import.meta.filename;', false],
]);
