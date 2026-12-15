<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/**
 * UAMS-Web/uams-statamic#2065: `npx playwright install --with-deps` refreshes every `apt`
 * source on a Linux runner, and the image's `packages.microsoft.com` source can answer 403,
 * which failed `CP browser smoke` before any test ran (run 49157888594). Every job that runs
 * that install removes the source first, on Linux only.
 *
 * A pure file-read check; it does not boot the framework.
 *
 * @command  php artisan test --compact tests/Feature/Config/PlaywrightMicrosoftAptSourceTest.php
 */

/**
 * Name the jobs, across every workflow, that run the Playwright install with system
 * dependencies but have no Linux-only step removing the Microsoft source before it.
 *
 * @return array{installs: int, unguarded: list<string>}
 */
function playwrightInstallsWithoutMicrosoftSourceRemoval(): array
{
    $installs = 0;
    $unguarded = [];

    foreach (glob(dirname(__DIR__, 3).'/.github/workflows/*.yml') ?: [] as $path) {
        $workflow = Yaml::parseFile($path);
        $jobs = is_array($workflow) && is_array($workflow['jobs'] ?? null) ? $workflow['jobs'] : [];

        foreach ($jobs as $jobName => $job) {
            $steps = is_array($job) && is_array($job['steps'] ?? null) ? $job['steps'] : [];
            $removed = false;

            foreach ($steps as $step) {
                $run = is_array($step) && is_string($step['run'] ?? null) ? $step['run'] : '';
                $if = is_array($step) && is_string($step['if'] ?? null) ? $step['if'] : '';

                // A removal step names the source, deletes with sudo rm, and runs on Linux alone
                if (str_contains($run, 'packages.microsoft.com') && str_contains($run, 'sudo rm') && $if === "runner.os == 'Linux'") {
                    $removed = true;
                }

                // An install with system dependencies counts as guarded only after a removal step
                if (str_contains($run, 'playwright install --with-deps')) {
                    $installs++;

                    if (! $removed) {
                        $unguarded[] = basename($path).':'.$jobName;
                    }
                }
            }
        }
    }

    return ['installs' => $installs, 'unguarded' => $unguarded];
}

it('removes the Microsoft apt source before every Playwright install with system dependencies', function (): void {
    $result = playwrightInstallsWithoutMicrosoftSourceRemoval();

    // At least one install must be found, or an empty unguarded list proves nothing
    expect($result['installs'])->toBeGreaterThan(0)
        ->and($result['unguarded'])->toBe([]);
})->coversNothing();
