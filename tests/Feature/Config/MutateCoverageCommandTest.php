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
