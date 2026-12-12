<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class);

/**
 * UAMS-Web/uams-statamic#1992: `.env.example` lists the two Press Ganey
 * credential names with empty values, so a person setting up an environment is
 * prompted to supply them. The real values are supplied per environment and
 * never committed. The test reads a file and names no class, so it is marked
 * `->coversNothing()`.
 *
 * @command php artisan test --compact tests/Feature/Config/PressGaneyEnvExampleTest.php
 */

/**
 * Parse `KEY=value` lines from `.env.example` into a map. Comment and blank
 * lines are skipped. Empty values stay empty strings.
 *
 * @return array<string, string>
 */
function pressGaneyEnvExampleMap(): array
{
    $path = base_path('.env.example');
    expect($path)->toBeFile();

    $map = [];

    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = rtrim($line, "\r");

        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        if (! str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $map[$key] = $value;
    }

    return $map;
}

it('lists the Press Ganey credential names with empty values', function (string $name): void {
    $map = pressGaneyEnvExampleMap();

    expect($map)->toHaveKey($name);
    expect($map[$name])->toBe('');
})->with([
    'application id' => 'PRESS_GANEY_APP_ID',
    'application secret' => 'PRESS_GANEY_APP_SECRET',
])->coversNothing();
