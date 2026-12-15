<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/**
 * UAMS-Web/uams-statamic#1942: the full mutation pass builds its shared coverage report from
 * only the test files that name a coverage target with `covers()`, as listed by
 * `scripts/check-test-declares-covers.php --list-covering`. The 921 files in
 * `tests/covers-declaration.baseline.txt` declare none, so each is recorded as covering every
 * line it runs, and a mutant on such a line runs all of them (#1851). This pins the caller's
 * `mutate-coverage-command`, so a change that runs the whole suite again, or drops the guard's
 * exit status, fails here.
 *
 * A pure file-read check; it does not boot the framework.
 *
 * @command  php artisan test --compact tests/Feature/Config/MutateCoverageCommandTest.php
 */
it('builds the full pass coverage report from the test files that name a target alone', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/ci.yml');
    $jobs = is_array($workflow) ? ($workflow['jobs'] ?? null) : null;
    $checks = is_array($jobs) ? ($jobs['checks'] ?? null) : null;
    $with = is_array($checks) ? ($checks['with'] ?? null) : null;
    $command = is_array($with) ? ($with['mutate-coverage-command'] ?? null) : null;

    // The guard's list is the only test selection, and `&&` stops the command when the guard
    // exits non-zero, so an empty list can never reach Pest as "run every test".
    expect($command)->toBe(
        'files=$(php scripts/check-test-declares-covers.php --list-covering) && '
        .'vendor/bin/pest --exclude-group=serial --do-not-fail-on-warning --do-not-fail-on-phpunit-warning --display-warnings '
        .'$files --coverage-php="$MUTATE_COVERAGE_OUT"'
    );
})->coversNothing();

/**
 * UAMS-Web/uams-statamic#2081: the coverage report runs Feature tests that read collections and
 * asset containers from the private submodules. A dispatch that turned `mutate` on without
 * `mutate-submodules` built the report on a tree with no `content/`, and 26 tests in 7 files
 * failed before any shard ran (run 49466485577). This holds the chain inputs to the submodules
 * the `pest` job checks out, and the token that fetches them.
 */
it('checks out the submodules the pest job uses for the mutation coverage report', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/ci.yml');
    $jobs = is_array($workflow) ? ($workflow['jobs'] ?? null) : null;
    $checks = is_array($jobs) && is_array($jobs['checks'] ?? null) ? $jobs['checks'] : [];
    $with = is_array($checks['with'] ?? null) ? $checks['with'] : [];
    $secrets = is_array($checks['secrets'] ?? null) ? $checks['secrets'] : [];
    $pest = is_array($jobs) && is_array($jobs['pest'] ?? null) ? $jobs['pest'] : [];
    $steps = is_array($pest['steps'] ?? null) ? $pest['steps'] : [];

    // Read the paths the pest job's submodule step passes after `--depth 1`
    $pestPaths = [];
    foreach ($steps as $step) {
        if (is_array($step) && ($step['name'] ?? null) === 'Check out the content, users and forms submodules') {
            $run = $step['run'] ?? null;
            preg_match('/--depth 1 ([^\n]+)/', is_string($run) ? $run : '', $match);
            $pestPaths = preg_split('/\s+/', trim($match[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        }
    }

    $submodules = $with['mutate-submodules'] ?? null;
    $mutatePaths = preg_split('/\s+/', trim(is_string($submodules) ? $submodules : ''), -1, PREG_SPLIT_NO_EMPTY);

    // The pest job's list is the control: it must name the submodules, or the comparison is empty
    expect($pestPaths)->toBe(['content', 'users', 'resources/forms'])
        ->and($mutatePaths)->toBe($pestPaths)
        ->and($secrets['mutate-submodules-token'] ?? null)->toBe('${{ secrets.COMPOSER_AUTH_TOKEN }}');
})->coversNothing();
