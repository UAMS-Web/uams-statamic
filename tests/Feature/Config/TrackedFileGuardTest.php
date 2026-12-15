<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * UAMS-Web/uams-statamic#2074: the `checks` call turns on the shared chain's `guard` job, which
 * fails when a tracked path looks like a dump, a spreadsheet, a key or an `.env` file, and
 * exempts two test fixtures by exact path through `guard-exclude`.
 *
 * The patterns below are the chain's built-in ones at `UAMS-Web/uams-ci-workflows` v0.29.2,
 * matched in any letter case as that job matches them. Reading the tracked files against them
 * here gives a local run the guard's verdict, which the shared runner cannot (its `guard.deny`
 * has no exemption), and keeps the exemption list exact: a new matching file fails, and so does
 * an exemption whose file no longer matches.
 *
 * @command  php artisan test --compact tests/Feature/Config/TrackedFileGuardTest.php
 */

/**
 * The chain's built-in guard patterns at v0.29.2, as one case-insensitive expression.
 */
const TRACKED_FILE_GUARD_PATTERN = '/wp-config\.php$|\.sql(\.gz)?$|\.(csv|tsv|xlsx?)$|\.env(\.|$)|\.pem$|\.key$/i';

/**
 * Read the `checks` call's `with:` block from ci.yml.
 *
 * @return array<array-key, mixed>
 */
function trackedFileGuardInputs(): array
{
    $workflow = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/ci.yml');
    $jobs = is_array($workflow) ? ($workflow['jobs'] ?? null) : null;
    $checks = is_array($jobs) ? ($jobs['checks'] ?? null) : null;
    $with = is_array($checks) ? ($checks['with'] ?? null) : null;

    return is_array($with) ? $with : [];
}

/**
 * Split a `guard-exclude` value on spaces and newlines, as the chain does.
 *
 * @return list<string>
 */
function trackedFileGuardExemptions(mixed $value): array
{
    $paths = preg_split('/\s+/', is_string($value) ? $value : '', -1, PREG_SPLIT_NO_EMPTY);

    return $paths === false ? [] : $paths;
}

it('turns the guard on and exempts only the two fixtures, by exact path', function (): void {
    $with = trackedFileGuardInputs();

    expect($with['guard'] ?? null)->toBeTrue()
        ->and(trackedFileGuardExemptions($with['guard-exclude'] ?? null))->toBe([
            'tests/Fixtures/GoogleBusinessProfile/categories.tsv',
            'tests/Fixtures/Imports/spreadsheet-import.csv',
        ]);
})->coversNothing();

it('matches exactly the exempted paths among the tracked files', function (): void {
    $process = new Process(['git', 'ls-files', '-z'], dirname(__DIR__, 3));
    $process->mustRun();
    $tracked = array_values(array_filter(explode("\0", $process->getOutput()), fn (string $path): bool => $path !== ''));

    $matched = array_values(array_filter(
        $tracked,
        fn (string $path): bool => preg_match(TRACKED_FILE_GUARD_PATTERN, $path) === 1
            && preg_match('#(^|/)\.env\.example$#', $path) !== 1,
    ));
    sort($matched);

    // Control: the expression finds the planted names it must, and passes the template
    expect(preg_grep(TRACKED_FILE_GUARD_PATTERN, ['Dump.SQL', 'people.xlsx', 'deploy.key', 'app/Models/User.php']))
        ->toBe(['Dump.SQL', 'people.xlsx', 'deploy.key'])
        ->and(count($tracked))->toBeGreaterThan(1000)
        ->and($matched)->toBe(trackedFileGuardExemptions(trackedFileGuardInputs()['guard-exclude'] ?? null));
})->coversNothing();
