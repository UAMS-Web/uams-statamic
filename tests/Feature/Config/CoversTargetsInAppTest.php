<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class);

/**
 * UAMS-Web/uams-statamic#1775: every `covers()` target under `tests/` is a class in `app/`.
 *
 * `phpunit.xml` limits coverage to `./app`. Under coverage, PHPUnit warns on every test whose `covers()` names a
 * class outside it ("is not a valid target for code coverage"), and Pest then exits 1 even when every test passes,
 * so the mutation pass's shared coverage run discards its report. Without coverage PHPUnit does not check the
 * targets at all, so nothing else reports the drift; it grows as code moves from `app/` into the add-ons.
 *
 * The guard reads each `covers()` call with PHP's tokenizer, resolves every target through the file's `use`
 * imports, and fails on any target whose class is not defined under `app/`, or cannot be found. The known-bad
 * fixture proves it can tell the two answers apart.
 *
 * @command  php artisan test --compact tests/Feature/Config/CoversTargetsInAppTest.php
 */

/**
 * The `covers()` targets in one PHP file that are not classes defined under `app/`, as `<target> (<reason>)`.
 *
 * @return list<string>
 */
function coversTargetsOutsideApp(string $path): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize((string) file_get_contents($path)),
        static fn (PhpToken $token): bool => ! $token->isIgnorable(),
    ));
    $imports = coversTargetImports($tokens);
    $app = realpath(base_path('app')).DIRECTORY_SEPARATOR;
    $outside = [];

    foreach (coversTargetNames($tokens) as $name) {
        $class = coversTargetResolve($name, $imports);

        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
            $outside[] = $class.' (not found)';

            continue;
        }

        $file = (new ReflectionClass($class))->getFileName();

        if (! is_string($file) || ! str_starts_with((string) realpath($file), $app)) {
            $outside[] = $class.' (outside app/)';
        }
    }

    return $outside;
}

/**
 * The file's top-level class imports, alias to fully qualified name.
 *
 * @param  list<PhpToken>  $tokens
 * @return array<string, string>
 */
function coversTargetImports(array $tokens): array
{
    $imports = [];
    $depth = 0;

    foreach ($tokens as $i => $token) {
        if ($token->text === '{' || $token->text === '(') {
            $depth++;
        } elseif ($token->text === '}' || $token->text === ')') {
            $depth--;
        }

        if ($depth !== 0 || ! $token->is(T_USE)) {
            continue;
        }

        $next = $tokens[$i + 1] ?? null;
        if ($next === null || $next->is([T_FUNCTION, T_CONST])) {
            continue;
        }

        $name = $next->text;
        $alias = $tokens[$i + 2] ?? null;
        $short = $alias !== null && $alias->is(T_AS) ? ($tokens[$i + 3] ?? $next)->text : substr((string) strrchr('\\'.$name, '\\'), 1);
        $imports[$short] = ltrim($name, '\\');
    }

    return $imports;
}

/**
 * The raw targets of every top-level `covers()` call: `Name::class` names and string literals.
 *
 * @param  list<PhpToken>  $tokens
 * @return list<string>
 */
function coversTargetNames(array $tokens): array
{
    $names = [];

    foreach ($tokens as $i => $token) {
        $previous = $tokens[$i - 1] ?? null;
        $isCall = $token->text === 'covers'
            && ($tokens[$i + 1] ?? null)?->text === '('
            && ($previous === null || in_array($previous->text, [';', '{', '}'], true) || $previous->is(T_OPEN_TAG));

        if (! $isCall) {
            continue;
        }

        $depth = 0;
        for ($j = $i + 1; $j < count($tokens); $j++) {
            $text = $tokens[$j]->text;
            $depth += match ($text) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth === 0) {
                break;
            }

            if ($tokens[$j]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && ($tokens[$j + 1] ?? null)?->is(T_DOUBLE_COLON)
                && ($tokens[$j + 2] ?? null)?->text === 'class') {
                $names[] = $text;
            } elseif ($tokens[$j]->is(T_CONSTANT_ENCAPSED_STRING)) {
                $names[] = '\\'.stripcslashes(substr($text, 1, -1));
            }
        }
    }

    return $names;
}

/**
 * A target name resolved through the imports: a leading `\` is already fully qualified, and the first segment of
 * any other name is an alias when one is imported.
 *
 * @param  array<string, string>  $imports
 */
function coversTargetResolve(string $name, array $imports): string
{
    if (str_starts_with($name, '\\')) {
        return ltrim($name, '\\');
    }

    $first = strstr($name, '\\', true);
    $head = $first === false ? $name : $first;
    $rest = $first === false ? '' : substr($name, strlen($first));

    return isset($imports[$head]) ? $imports[$head].$rest : $name;
}

it('reports each covers() target the known-bad fixture names outside app/, and none of its app/ classes', function (): void {
    expect(coversTargetsOutsideApp(base_path('tests/Fixtures/CoversTargets/covers-outside-app.php.txt')))->toBe([
        'UAMSWeb\Aether\Fieldtypes\Fieldtypes\Email (outside app/)',
        'UAMSWeb\Aether\Fieldtypes\Traits\PresetOptions (outside app/)',
        'UAMSWeb\Aether\Fieldtypes\Rules\ZipCode (outside app/)',
        'NoSuchClassAnywhere (not found)',
    ]);
});

it('names only classes under app/ in every covers() call under tests/', function (): void {
    $files = [];
    $calls = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('tests'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! $file instanceof SplFileInfo || ! str_ends_with($file->getFilename(), 'Test.php')) {
            continue;
        }

        $path = $file->getPathname();
        $source = (string) file_get_contents($path);
        $calls += preg_match('/^covers\(/m', $source);

        foreach (coversTargetsOutsideApp($path) as $outside) {
            $files[] = substr($path, strlen(base_path()) + 1).': '.$outside;
        }
    }

    sort($files);

    // A sweep that read no covers() call would pass on nothing, so the count it read is part of the assertion.
    // 150 files carried one after #2041 moved the schema type picker tests to aether-enums.
    expect($calls)->toBeGreaterThan(100)
        ->and($files)->toBe([]);
});
