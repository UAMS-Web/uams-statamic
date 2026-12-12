<?php

declare(strict_types=1);

/**
 * Coverage-declaration guard (UAMS-Web/uams-statamic#1851): fail when a test file under
 * `tests/Unit` or `tests/Feature` declares no coverage target and is not on the committed
 * baseline of files that predate the rule.
 *
 * Why it matters to the mutation pass: PHPUnit keeps a test's line coverage only for the
 * targets its `covers()` names, so a test that declares none is recorded as covering every
 * line it executes, the application's boot code included. Measured on #1851, about 10,300
 * such tests cover each of 901 boot-wide lines, and a mutant on one of them runs all of
 * them. The decision on #1851 leaves that code out of the full pass and adds `covers()` to
 * the existing tests in batches under #255; this guard keeps new tests from adding to the
 * list meanwhile.
 *
 * What counts as a declaration, read from PHP tokens so the word in a comment, a docblock
 * or a string does not count:
 *
 *   - Pest's file-level `covers()` function (`covers(Foo::class);`, `\covers(...)`,
 *     `Pest\covers(...)`), which narrows the coverage of every test in the file;
 *   - a test's own `->covers()`, `->coversClass()`, `->coversTrait()`, `->coversFunction()`
 *     or `->coversNothing()`. `coversNothing()` is for a test whose subject is not a class
 *     in `app/`, such as a script or a configuration file: PHPUnit then records no coverage
 *     for it.
 *
 * `mutates()` does NOT count. Pest's `mutates()` only groups the file and, without `--path`,
 * filters the classes to mutate; it never narrows coverage, so a file declaring only
 * `mutates()` is still credited with the boot code.
 *
 * Two limits, both accepted: the check is per file, so one declaration satisfies it for
 * every test in the file, including a later test with none; and a method named like one of
 * the above on another object (`$schema->covers(...)`) is read as a declaration.
 *
 * The baseline ({@see BASELINE}) lists, one repository-relative path a line, the test files
 * that declared nothing when the guard was added. Two things fail against it:
 *
 *   - a test file that declares nothing and is not listed (a new test, or a renamed one);
 *   - a listed file that now declares, or no longer exists, so the list only shrinks
 *     and a stale entry cannot later hide a file that loses its declaration.
 *
 * Before scanning, every run checks the inline control cases ({@see controlCases()}) and
 * exits 2 unless each is read correctly.
 *
 * `--list-covering` prints the test files that name a coverage target, space-separated on one
 * line of stdout, for the full mutation pass's coverage command (UAMS-Web/uams-statamic#1942):
 * the shared coverage report is built from those files alone, so each mutant runs only the tests
 * whose `covers()` names its class, and a class no listed test names reads as uncovered. A file
 * whose only declaration is `coversNothing()` is left out: PHPUnit records no coverage for its
 * tests, so they add nothing to the report and no mutant ever runs them, and running them there
 * only costs time and lets their failure stop the whole pass (run 48954511091 stopped on one).
 * The count goes to stderr, so the job log records how many files ran. It reads no baseline. It
 * exits 2 when no file names a target, so a command built on it cannot fall back to the whole
 * suite.
 *
 * Usage:
 *   php scripts/check-test-declares-covers.php                    scan and compare with the baseline
 *   php scripts/check-test-declares-covers.php --write-baseline   rewrite the baseline from the tree
 *   php scripts/check-test-declares-covers.php --list-covering    print the files that name a target
 *   php scripts/check-test-declares-covers.php --root=<dir>       scan another tree (for the tests)
 *
 * Exit codes: 0 clean, 1 a file or a baseline entry fails, 2 the check could not run.
 */
const BASELINE = 'tests/covers-declaration.baseline.txt';

/** @var list<string> */
const SCANNED_DIRECTORIES = ['tests/Unit', 'tests/Feature'];

/** The file-level function, by every name it can be called with. */
const FUNCTION_NAMES = ['covers', '\covers', 'Pest\covers', '\Pest\covers'];

/** The test methods that narrow a test's coverage. */
const METHOD_NAMES = ['covers', 'coversClass', 'coversTrait', 'coversFunction', 'coversNothing'];

/**
 * Whether the PHP source declares a coverage target, as the docblock above defines it.
 *
 * @param  bool  $countCoversNothing  Whether `coversNothing()` counts; false asks whether the
 *                                    source names a target that coverage is recorded for
 */
function declaresCoverage(string $source, bool $countCoversNothing = true): bool
{
    $methodNames = array_map(strtolower(...), METHOD_NAMES);

    if (! $countCoversNothing) {
        $methodNames = array_values(array_diff($methodNames, [strtolower('coversNothing')]));
    }

    $tokens = array_values(array_filter(
        PhpToken::tokenize($source),
        static fn (PhpToken $token): bool => ! $token->isIgnorable(),
    ));

    foreach ($tokens as $index => $token) {
        if (($tokens[$index + 1] ?? null)?->text !== '(') {
            continue;
        }

        $previous = $tokens[$index - 1] ?? null;
        // PHP function and method names are case-insensitive, so compare lowercased.
        $name = strtolower($token->text);

        // A test's own method: `->covers(...)` or `?->coversNothing()`.
        if ($previous !== null && $previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            if ($token->is(T_STRING) && in_array($name, $methodNames, true)) {
                return true;
            }

            continue;
        }

        // The file-level function, which is neither a static call nor a declaration.
        if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
            && in_array($name, array_map(strtolower(...), FUNCTION_NAMES), true)
            && ! ($previous !== null && $previous->is([T_DOUBLE_COLON, T_FUNCTION, T_NEW]))) {
            return true;
        }
    }

    return false;
}

/**
 * The control cases every run checks first: source, whether it declares, and whether it
 * names a target (the reading `--list-covering` uses, where `coversNothing()` does not count).
 *
 * @return array<string, array{string, bool, bool}>
 */
function controlCases(): array
{
    return [
        'a file-level covers() call' => ["<?php\ncovers(Foo::class);\nit('works', fn () => true);\n", true, true],
        'a fully qualified Pest\covers() call' => ["<?php\n\Pest\covers(Foo::class);\n", true, true],
        'a covers() method on a test' => ["<?php\nit('works', fn () => true)->covers(Foo::class);\n", true, true],
        'a coversClass() method on a test' => ["<?php\ntest('works', fn () => true)->coversClass(Foo::class);\n", true, true],
        'a coversNothing() method on a test' => ["<?php\nit('reads a file', fn () => true)->coversNothing();\n", true, false],
        'coversNothing() beside a covers() call' => ["<?php\ncovers(Foo::class);\nit('reads a file', fn () => true)->coversNothing();\n", true, true],
        'no declaration' => ["<?php\nit('works', fn () => true);\n", false, false],
        'only mutates(), which narrows no coverage' => ["<?php\nmutates(Foo::class);\nit('works', fn () => true);\n", false, false],
        'covers() only in a comment and a string' => ["<?php\n// covers(Foo::class);\n/** covers(Foo::class) */\nit('covers(Foo::class)', fn () => true);\n", false, false],
        'a function named covers declared, not called' => ["<?php\nfunction covers(string \$x): void {}\n", false, false],
        'a static covers() call on another class' => ["<?php\nFoo::covers(Bar::class);\n", false, false],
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
    $list = false;

    foreach ($arguments as $argument) {
        if ($argument === '--write-baseline') {
            $write = true;
        } elseif ($argument === '--list-covering') {
            $list = true;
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

    foreach (controlCases() as $name => [$source, $declares, $namesTarget]) {
        if (declaresCoverage($source) !== $declares || declaresCoverage($source, false) !== $namesTarget) {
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
    $covering = [];

    foreach ($files as $file) {
        $source = file_get_contents($root.'/'.$file);

        if ($source === false) {
            fwrite(STDERR, "Cannot read {$file}.\n");

            return 2;
        }

        if (! declaresCoverage($source)) {
            $undeclared[] = $file;
        } elseif (declaresCoverage($source, false)) {
            $covering[] = $file;
        }
    }

    if ($list) {
        if ($covering === []) {
            fwrite(STDERR, 'None of the '.count($files)." test files names a coverage target: nothing to list.\n");

            return 2;
        }

        $nothingOnly = count($files) - count($undeclared) - count($covering);

        fwrite(STDERR, 'Listing '.count($covering).' of '.count($files).' test files, the ones that name a coverage target ('.count($undeclared).' declare none, '.$nothingOnly." declare only coversNothing()).\n");
        echo implode(' ', $covering)."\n";

        return 0;
    }

    $baselinePath = $root.'/'.BASELINE;

    if ($write) {
        $header = "# Test files that declared no coverage target (covers() or coversNothing()) when the guard was added (#1851).\n"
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
            $failures[] = "{$file}: declares no coverage target. Name the classes it tests with covers(), or mark it ->coversNothing().";
        }
    }

    $undeclaredSet = array_flip($undeclared);

    foreach ($baseline as $entry) {
        if (! isset($present[$entry])) {
            $failures[] = "{$entry}: listed in ".BASELINE.' but no longer exists. Remove its line.';
        } elseif (! isset($undeclaredSet[$entry])) {
            $failures[] = "{$entry}: now declares a coverage target. Remove its line from ".BASELINE.'.';
        }
    }

    echo 'Scanned '.count($files).' test files; '.count($undeclared).' declare no coverage target, '.count($baseline)." listed in the baseline.\n";

    if ($failures !== []) {
        foreach ($failures as $failure) {
            echo "  {$failure}\n";
        }

        return 1;
    }

    echo "Every test file declares a coverage target, or is listed in the baseline.\n";

    return 0;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(runGuard(array_slice($argv, 1)));
}
