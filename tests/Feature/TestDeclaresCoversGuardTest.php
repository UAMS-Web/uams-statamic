<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * UAMS-Web/uams-statamic#1851: the coverage-declaration guard,
 * `scripts/check-test-declares-covers.php`, fails a test file that declares none of
 * `covers()`, `mutates()` and `coversNothing()` unless the committed baseline lists it,
 * and fails a baseline entry that has gained a declaration or no longer exists.
 *
 * Driven as a subprocess over throwaway fixture trees, like
 * `tests/Feature/SkipBaselineGuardTest.php`, so the exit code and the printed file names
 * that the `test-isolation-guard` job reads are what is pinned. Each tree lives under a
 * per-run `sys_get_temp_dir()` path, so the test is parallel-safe.
 *
 * @command  php artisan test --compact tests/Feature/TestDeclaresCoversGuardTest.php
 */
$script = dirname(__DIR__, 2).'/scripts/check-test-declares-covers.php';

/**
 * Write a fixture tree holding the given test files and baseline lines.
 *
 * @param  array<string, string>  $files  Repository-relative path to PHP source
 * @param  list<string>|null  $baseline  Baseline lines, or null for no baseline file
 */
$writeTree = function (array $files, ?array $baseline): string {
    $root = sys_get_temp_dir().'/covers-guard-'.bin2hex(random_bytes(6));

    foreach ($files as $path => $source) {
        if (! is_dir(dirname($root.'/'.$path))) {
            mkdir(dirname($root.'/'.$path), 0777, true);
        }
        file_put_contents($root.'/'.$path, $source);
    }

    if ($baseline !== null) {
        if (! is_dir($root.'/tests')) {
            mkdir($root.'/tests', 0777, true);
        }
        file_put_contents($root.'/tests/covers-declaration.baseline.txt', "# header\n".implode("\n", $baseline)."\n");
    }

    return $root;
};

/**
 * Remove a fixture tree.
 */
$removeTree = function (string $root): void {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($root);
};

/**
 * Run the guard over a tree, returning its exit code and output.
 *
 * @param  list<string>  $arguments
 * @return array{int, string}
 */
$runGuard = function (string $root, array $arguments = []) use ($script): array {
    $process = new Process([PHP_BINARY, $script, '--root='.$root, ...$arguments]);
    $process->run();

    return [(int) $process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
};

$declared = "<?php\ncovers(App\\Foo::class);\nit('works', fn () => true);\n";
$declaredByMethod = "<?php\nit('reads a file', fn () => true)->coversNothing();\n";
$undeclared = "<?php\n// covers(App\\Foo::class);\nit('works', fn () => true);\n";

it('passes a tree where every test file declares or is listed', function () use ($writeTree, $removeTree, $runGuard, $declared, $declaredByMethod, $undeclared): void {
    $root = $writeTree([
        'tests/Feature/DeclaredTest.php' => $declared,
        'tests/Unit/ScriptTest.php' => $declaredByMethod,
        'tests/Feature/OldTest.php' => $undeclared,
    ], ['tests/Feature/OldTest.php']);

    [$code, $output] = $runGuard($root);
    $removeTree($root);

    expect($code)->toBe(0)
        ->and($output)->toContain('Scanned 3 test files; 1 declare');
})->coversNothing();

it('fails a new test file that declares nothing, naming it', function () use ($writeTree, $removeTree, $runGuard, $declared, $undeclared): void {
    $root = $writeTree([
        'tests/Feature/DeclaredTest.php' => $declared,
        'tests/Feature/NewTest.php' => $undeclared,
    ], []);

    [$code, $output] = $runGuard($root);
    $removeTree($root);

    expect($code)->toBe(1)
        ->and($output)->toContain('tests/Feature/NewTest.php: declares none of covers(), mutates() and coversNothing()');
})->coversNothing();

it('fails a baseline entry that now declares, so the list only shrinks', function () use ($writeTree, $removeTree, $runGuard, $declared): void {
    $root = $writeTree(['tests/Feature/FixedTest.php' => $declared], ['tests/Feature/FixedTest.php']);

    [$code, $output] = $runGuard($root);
    $removeTree($root);

    expect($code)->toBe(1)
        ->and($output)->toContain('tests/Feature/FixedTest.php: now declares covers(), mutates() or coversNothing()');
})->coversNothing();

it('fails a baseline entry whose file no longer exists', function () use ($writeTree, $removeTree, $runGuard, $declared): void {
    $root = $writeTree(['tests/Feature/DeclaredTest.php' => $declared], ['tests/Feature/GoneTest.php']);

    [$code, $output] = $runGuard($root);
    $removeTree($root);

    expect($code)->toBe(1)
        ->and($output)->toContain('tests/Feature/GoneTest.php: listed in tests/covers-declaration.baseline.txt but no longer exists');
})->coversNothing();

it('cannot run without a baseline file, rather than passing', function () use ($writeTree, $removeTree, $runGuard, $declared): void {
    $root = $writeTree(['tests/Feature/DeclaredTest.php' => $declared], null);

    [$code, $output] = $runGuard($root);
    $removeTree($root);

    expect($code)->toBe(2)
        ->and($output)->toContain('Cannot read tests/covers-declaration.baseline.txt');
})->coversNothing();

it('cannot run on a tree with no test files, rather than passing', function () use ($writeTree, $removeTree, $runGuard): void {
    $root = $writeTree(['tests/Feature/README.md' => 'notes'], []);

    [$code, $output] = $runGuard($root);
    $removeTree($root);

    expect($code)->toBe(2)
        ->and($output)->toContain('No test files found');
})->coversNothing();

it('writes the baseline from the tree, listing only the undeclared files', function () use ($writeTree, $removeTree, $runGuard, $declared, $undeclared): void {
    $root = $writeTree([
        'tests/Feature/DeclaredTest.php' => $declared,
        'tests/Unit/BTest.php' => $undeclared,
        'tests/Feature/ATest.php' => $undeclared,
    ], null);

    [$code] = $runGuard($root, ['--write-baseline']);
    $baseline = (string) file_get_contents($root.'/tests/covers-declaration.baseline.txt');
    [$checkCode] = $runGuard($root);
    $removeTree($root);

    $entries = array_values(array_filter(explode("\n", $baseline), fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#')));

    expect($code)->toBe(0)
        ->and($entries)->toBe(['tests/Feature/ATest.php', 'tests/Unit/BTest.php'])
        ->and($checkCode)->toBe(0);
})->coversNothing();
