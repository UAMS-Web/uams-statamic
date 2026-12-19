<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * UAMS-Web/uams-statamic#1851: the coverage-declaration guard,
 * `scripts/check-test-declares-covers.php`, fails a test file that declares no coverage
 * target (`covers()` or `coversNothing()`; `mutates()` alone does not count) unless the
 * committed baseline lists it,
 * and fails a baseline entry that has gained a declaration or no longer exists.
 *
 * Driven as a subprocess over throwaway fixture trees, like
 * `tests/Feature/SkipBaselineGuardTest.php`, so the exit code and the printed file names
 * that the `test-isolation-guard` job reads are what is pinned. Each tree lives under a
 * per-run `sys_get_temp_dir()` path, so the test is parallel-safe.
 *
 * @command  php artisan test --compact tests/Feature/TestDeclaresCoversGuardTest.php
 */
/**
 * Write a fixture tree holding the given test files and baseline lines.
 *
 * @param  array<string, string>  $files  Repository-relative path to PHP source
 * @param  list<string>|null  $baseline  Baseline lines, or null for no baseline file
 */
function coversGuardWriteTree(array $files, ?array $baseline): string
{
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
}

/**
 * Remove a fixture tree.
 */
function coversGuardRemoveTree(string $root): void
{
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

    foreach ($items as $item) {
        if (! $item instanceof SplFileInfo) {
            continue;
        }

        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($root);
}

/**
 * Run the guard over a tree, returning its exit code and output.
 *
 * @param  list<string>  $arguments
 * @return array{int, string}
 */
function coversGuardRun(string $root, array $arguments = []): array
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/check-test-declares-covers.php', '--root='.$root, ...$arguments]);
    $process->run();

    return [(int) $process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

$declared = "<?php\ncovers(App\\Foo::class);\nit('works', fn () => true);\n";
$declaredByMethod = "<?php\nit('reads a file', fn () => true)->coversNothing();\n";
$undeclared = "<?php\n// covers(App\\Foo::class);\nit('works', fn () => true);\n";

it('passes a tree where every test file declares or is listed', function () use ($declared, $declaredByMethod, $undeclared): void {
    $root = coversGuardWriteTree([
        'tests/Feature/DeclaredTest.php' => $declared,
        'tests/Unit/ScriptTest.php' => $declaredByMethod,
        'tests/Feature/OldTest.php' => $undeclared,
    ], ['tests/Feature/OldTest.php']);

    [$code, $output] = coversGuardRun($root);
    coversGuardRemoveTree($root);

    expect($code)->toBe(0)
        ->and($output)->toContain('Scanned 3 test files; 1 declare');
})->coversNothing();

it('fails a new test file that declares nothing, naming it', function () use ($declared, $undeclared): void {
    $root = coversGuardWriteTree([
        'tests/Feature/DeclaredTest.php' => $declared,
        'tests/Feature/NewTest.php' => $undeclared,
    ], []);

    [$code, $output] = coversGuardRun($root);
    coversGuardRemoveTree($root);

    expect($code)->toBe(1)
        ->and($output)->toContain('tests/Feature/NewTest.php: declares no coverage target');
})->coversNothing();

it('fails a file that declares only mutates(), which narrows no coverage', function () use ($declared): void {
    $root = coversGuardWriteTree([
        'tests/Feature/DeclaredTest.php' => $declared,
        'tests/Feature/MutatesOnlyTest.php' => "<?php\nmutates(App\Foo::class);\nit('works', fn () => true);\n",
    ], []);

    [$code, $output] = coversGuardRun($root);
    coversGuardRemoveTree($root);

    expect($code)->toBe(1)
        ->and($output)->toContain('tests/Feature/MutatesOnlyTest.php: declares no coverage target');
})->coversNothing();

it('fails a baseline entry that now declares, so the list only shrinks', function () use ($declared): void {
    $root = coversGuardWriteTree(['tests/Feature/FixedTest.php' => $declared], ['tests/Feature/FixedTest.php']);

    [$code, $output] = coversGuardRun($root);
    coversGuardRemoveTree($root);

    expect($code)->toBe(1)
        ->and($output)->toContain('tests/Feature/FixedTest.php: now declares a coverage target');
})->coversNothing();

it('fails a baseline entry whose file no longer exists', function () use ($declared): void {
    $root = coversGuardWriteTree(['tests/Feature/DeclaredTest.php' => $declared], ['tests/Feature/GoneTest.php']);

    [$code, $output] = coversGuardRun($root);
    coversGuardRemoveTree($root);

    expect($code)->toBe(1)
        ->and($output)->toContain('tests/Feature/GoneTest.php: listed in tests/covers-declaration.baseline.txt but no longer exists');
})->coversNothing();

it('cannot run without a baseline file, rather than passing', function () use ($declared): void {
    $root = coversGuardWriteTree(['tests/Feature/DeclaredTest.php' => $declared], null);

    [$code, $output] = coversGuardRun($root);
    coversGuardRemoveTree($root);

    expect($code)->toBe(2)
        ->and($output)->toContain('Cannot read tests/covers-declaration.baseline.txt');
})->coversNothing();

it('cannot run on a tree with no test files, rather than passing', function (): void {
    $root = coversGuardWriteTree(['tests/Feature/README.md' => 'notes'], []);

    [$code, $output] = coversGuardRun($root);
    coversGuardRemoveTree($root);

    expect($code)->toBe(2)
        ->and($output)->toContain('No test files found');
})->coversNothing();

it('writes the baseline from the tree, listing only the undeclared files', function () use ($declared, $undeclared): void {
    $root = coversGuardWriteTree([
        'tests/Feature/DeclaredTest.php' => $declared,
        'tests/Unit/BTest.php' => $undeclared,
        'tests/Feature/ATest.php' => $undeclared,
    ], null);

    [$code] = coversGuardRun($root, ['--write-baseline']);
    $baseline = (string) file_get_contents($root.'/tests/covers-declaration.baseline.txt');
    [$checkCode] = coversGuardRun($root);
    coversGuardRemoveTree($root);

    $entries = array_values(array_filter(explode("\n", $baseline), fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#')));

    expect($code)->toBe(0)
        ->and($entries)->toBe(['tests/Feature/ATest.php', 'tests/Unit/BTest.php'])
        ->and($checkCode)->toBe(0);
})->coversNothing();

it('lists only the files that name a target, leaving out coversNothing() alone, with the counts on stderr', function () use ($declared, $declaredByMethod, $undeclared): void {
    $root = coversGuardWriteTree([
        'tests/Feature/DeclaredTest.php' => $declared,
        'tests/Feature/MixedTest.php' => "<?php\nit('works', fn () => true)->covers(App\\Foo::class);\nit('reads a file', fn () => true)->coversNothing();\n",
        'tests/Unit/ScriptTest.php' => $declaredByMethod,
        'tests/Feature/OldTest.php' => $undeclared,
    ], null);

    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/check-test-declares-covers.php', '--root='.$root, '--list-covering']);
    $process->run();
    coversGuardRemoveTree($root);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toBe("tests/Feature/DeclaredTest.php tests/Feature/MixedTest.php\n")
        ->and($process->getErrorOutput())->toContain('Listing 2 of 4 test files')
        ->and($process->getErrorOutput())->toContain('1 declare none, 1 declare only coversNothing()');
})->coversNothing();

it('lists nothing and exits 2 when no file names a target, so a command cannot fall back to the whole suite', function () use ($declaredByMethod, $undeclared): void {
    $root = coversGuardWriteTree([
        'tests/Feature/OldTest.php' => $undeclared,
        'tests/Unit/ScriptTest.php' => $declaredByMethod,
    ], null);

    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/check-test-declares-covers.php', '--root='.$root, '--list-covering']);
    $process->run();
    coversGuardRemoveTree($root);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('nothing to list');
})->coversNothing();
