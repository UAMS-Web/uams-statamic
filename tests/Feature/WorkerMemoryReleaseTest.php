<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class);

/**
 * Guards a test worker against holding the memory that earlier tests freed (UAMS-Web/uams-statamic#2843).
 *
 * @command  php artisan test --compact tests/Feature/WorkerMemoryReleaseTest.php
 */
it('gives the memory an earlier test freed back to the system', function (): void {
    $megabyte = 1024 * 1024;

    // Small values, as rendered content leaves behind: PHP returns a large one on its own
    $values = array_map(static fn (int $i): string => str_repeat('x', 400).$i, range(1, 500_000));
    expect(count($values))->toBe(500_000);
    unset($values);

    $held = memory_get_usage(true);

    // The premise: freeing the values did not return them
    expect($held - memory_get_usage())->toBeGreaterThan(190 * $megabyte);

    // The next test's boot
    (new ($this::class)('worker_memory_probe'))->createApplication();

    expect(memory_get_usage(true))->toBeLessThan($held - 150 * $megabyte);
})->coversNothing();
