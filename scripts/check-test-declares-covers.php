<?php

declare(strict_types=1);

/**
 * Coverage-declaration guard (UAMS-Web/uams-statamic#1851): fail when a test file under
 * `tests/Unit` or `tests/Feature` declares none of `covers()`, `mutates()` and
 * `coversNothing()` and is not on the committed baseline of files that predate the rule.
 *
 * `coversNothing()` is the declaration for a test whose subject is not a class in `app/`,
 * such as a test of a script or a configuration file: PHPUnit then records no coverage
 * for it, so it cannot be credited to the boot code either.
 *
 * Why it matters to the mutation pass: PHPUnit keeps a test's line coverage only for the
 * targets its `covers()` names, so a test that declares none is recorded as covering every
 * line it executes, the application's boot code included. Measured on #1851, about 10,300
 * such tests cover each of 901 boot-wide lines, and a mutant on one of them runs all of
 * them. The decision on #1851 leaves that code out of the full pass and adds `covers()` to
 * the existing tests in batches under #255; this guard keeps new tests from adding to the
 * list meanwhile.
 *
 * The baseline ({@see BASELINE}) lists, one repository-relative path a line, the test files
 * that declared neither when the guard was added. Two things fail against it:
 *
 *   - a test file that declares neither and is not listed (a new test, or a renamed one);
 *   - a listed file that now declares one, or no longer exists, so the list only shrinks
 *     and a stale entry cannot later hide a file that loses its declaration.
 *
 * A declaration is a call named `covers`, `mutates` or `coversNothing`, as a function
 * (`covers(Foo::class);`) or a method (`->covers(...)`, `->coversNothing()`), read from PHP tokens, so the word in a comment, a
 * docblock or a string does not count. Before scanning, every run checks the inline
 * control cases ({@see controlCases()}) and exits 2 unless each is read correctly.
 *
 * Usage:
 *   php scripts/check-test-declares-covers.php                    scan and compare with the baseline
 *   php scripts/check-test-declares-covers.php --write-baseline   rewrite the baseline from the tree
 *   php scripts/check-test-declares-covers.php --root=<dir>       scan another tree (for the tests)
 *
 * Exit codes: 0 clean, 1 a file or a baseline entry fails, 2 the check could not run.
 */
const BASELINE = 'tests/covers-declaration.baseline.txt';

/** @var list<string> */
const SCANNED_DIRECTORIES = ['tests/Unit', 'tests/Feature'];

/**
 * Whether the PHP source declares a `covers()`, `mutates()` or `coversNothing()` call.
 */
function declaresCoverage(string $source): bool
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($source),
        static fn (PhpToken $token): bool => ! $token->isIgnorable(),
    ));

    foreach ($tokens as $index => $token) {
        // PHP function and method names are case-insensitive, so compare lowercased.
        if (! $token->is(T_STRING) || ! in_array(strtolower($token->text), array_map(strtolower(...), ['covers', 'coversNothing', 'mutates']), true)) {
            continue;
        }

        $next = $tokens[$index + 1] ?? null;
        $previous = $tokens[$index - 1] ?? null;

        if ($next === null || $next->text !== '(') {
            continue;
        }

        // A declaration of a function or method named covers is not a call to it.
        if ($previous !== null && $previous->is(T_FUNCTION)) {
            continue;
        }

        return true;
    }

    return false;
}

/**
 * The control cases every run checks first: source, and whether it declares.
 *
 * @return array<string, array{string, bool}>
 */
function controlCases(): array
{
    return [
        'a file-level covers() call' => ["<?php\ncovers(Foo::class);\nit('works', fn () => true);\n", true],
        'a mutates() call' => ["<?php\nmutates(Foo::class);\n", true],
        'a coversNothing() method on a test' => ["<?php\nit('reads a file', fn () => true)->coversNothing();\n", true],
        'a covers() method on a test' => ["<?php\nit('works', fn () => true)->covers(Foo::class);\n", true],
        'no declaration' => ["<?php\nit('works', fn () => true);\n", false],
        'covers() only in a comment and a string' => ["<?php\n// covers(Foo::class);\n/** mutates(Foo::class) */\nit('covers(Foo::class)', fn () => true);\n", false],
        'a function named covers declared, not called' => ["<?php\nfunction covers(string \$x): void {}\n", false],
    ];
}

/**
 * The test files under the scanned directories, repository-relative with forward slashes, sorted.
 *
 * @return list<string>
 */
function testFiles(string $root): array
{
    $files = [];

    foreach (SCANNED_DIRECTORIES as $directory) {
        $path = $root.'/'.$directory;

        if (! is_dir($path)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $root)) + 1);
                $files[] = $relative;
            }
        }
    }

    sort($files, SORT_STRING);

    return $files;
}

/**
 * The baseline entries, or null when the file cannot be read.
 *
 * @return list<string>|null
 */
function readBaseline(string $path): ?array
{
    if (! is_file($path)) {
        return null;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES);

    if ($lines === false) {
        return null;
    }

    return array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#')));
}

/**
 * Runs the guard and returns its exit code.
 *
 * @param  list<string>  $arguments
 */
function runGuard(array $arguments): int
{
    $root = getcwd();
    $write = false;

    foreach ($arguments as $argument) {
        if ($argument === '--write-baseline') {
            $write = true;
        } elseif (str_starts_with($argument, '--root=')) {
            $root = substr($argument, strlen('--root='));
        } else {
            fwrite(STDERR, "Unknown argument: {$argument}\n");

            return 2;
        }
    }

    if (! is_string($root) || ! is_dir($root)) {
        fwrite(STDERR, "The tree to scan does not exist.\n");

        return 2;
    }

    $root = rtrim(str_replace('\\', '/', $root), '/');

    foreach (controlCases() as $name => [$source, $expected]) {
        if (declaresCoverage($source) !== $expected) {
            fwrite(STDERR, "Control case misread ({$name}): the scan cannot be trusted.\n");

            return 2;
        }
    }

    $files = testFiles($root);

    if ($files === []) {
        fwrite(STDERR, 'No test files found under '.implode(' or ', SCANNED_DIRECTORIES).": nothing was checked.\n");

        return 2;
    }

    $undeclared = [];

    foreach ($files as $file) {
        $source = file_get_contents($root.'/'.$file);

        if ($source === false) {
            fwrite(STDERR, "Cannot read {$file}.\n");

            return 2;
        }

        if (! declaresCoverage($source)) {
            $undeclared[] = $file;
        }
    }

    $baselinePath = $root.'/'.BASELINE;

    if ($write) {
        $header = "# Test files that declared none of covers(), mutates() and coversNothing() when the guard was added (#1851).\n"
            ."# Written by: php scripts/check-test-declares-covers.php --write-baseline\n"
            ."# The list only shrinks: add covers() to a file, then remove its line (#255).\n";

        if (file_put_contents($baselinePath, $header.implode("\n", $undeclared)."\n") === false) {
            fwrite(STDERR, "Cannot write {$baselinePath}.\n");

            return 2;
        }

        echo 'Wrote '.count($undeclared).' of '.count($files).' test files to '.BASELINE.".\n";

        return 0;
    }

    $baseline = readBaseline($baselinePath);

    if ($baseline === null) {
        fwrite(STDERR, 'Cannot read '.BASELINE.".\n");

        return 2;
    }

    $listed = array_flip($baseline);
    $present = array_flip($files);
    $failures = [];

    foreach ($undeclared as $file) {
        if (! isset($listed[$file])) {
            $failures[] = "{$file}: declares none of covers(), mutates() and coversNothing(). Name the classes it tests with covers().";
        }
    }

    $undeclaredSet = array_flip($undeclared);

    foreach ($baseline as $entry) {
        if (! isset($present[$entry])) {
            $failures[] = "{$entry}: listed in ".BASELINE.' but no longer exists. Remove its line.';
        } elseif (! isset($undeclaredSet[$entry])) {
            $failures[] = "{$entry}: now declares covers(), mutates() or coversNothing(). Remove its line from ".BASELINE.'.';
        }
    }

    echo 'Scanned '.count($files).' test files; '.count($undeclared).' declare none of covers(), mutates() and coversNothing(), '.count($baseline)." listed in the baseline.\n";

    if ($failures !== []) {
        foreach ($failures as $failure) {
            echo "  {$failure}\n";
        }

        return 1;
    }

    echo "Every test file declares covers(), mutates() or coversNothing(), or is listed in the baseline.\n";

    return 0;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(runGuard(array_slice($argv, 1)));
}
