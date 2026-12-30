<?php

declare(strict_types=1);

use Statamic\Console\Processes\Process;
use Tests\TestCase;

/**
 * Pins that a test process keeps the memory limit it was started with (#2659).
 *
 * Statamic lifts PHP's `memory_limit` when it starts a process or generates an image. The mutation
 * jobs rely on a limit, so that a mutant that fills memory without end fails alone.
 */
uses(TestCase::class);

it('keeps the memory limit when Statamic asks for more memory', function (): void {
    $before = mustBeString(ini_get('memory_limit'), 'the memory limit');

    try {
        ini_set('memory_limit', '3G');
        $this->refreshApplication();

        Process::create()->toEleven();

        expect(ini_get('memory_limit'))->toBe('3G');
    } finally {
        ini_set('memory_limit', $before);
    }
})->coversNothing();
