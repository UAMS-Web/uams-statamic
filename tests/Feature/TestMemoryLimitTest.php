<?php

declare(strict_types=1);

use Statamic\Console\Processes\Process;
use Symfony\Component\Process\Process as PhpProcess;
use Tests\Support\TestLimits;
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

it('can limit a test in a process that already holds more than a gigabyte', function (): void {
    // A process of its own, so this worker does not keep the memory
    $code = 'require $argv[1]; $held = str_repeat("x", 1100 * 1024 * 1024); '.TestLimits::class.'::apply(); '
        .'echo (int) ((int) ini_get("memory_limit") - memory_get_usage(true) > 900 * 1024 * 1024);';
    $process = new PhpProcess([PHP_BINARY, '-d', 'memory_limit=-1', '-r', $code, __DIR__.'/../Support/TestLimits.php']);
    $process->run();

    expect($process->getOutput().$process->getErrorOutput())->toBe('1');
})->coversNothing();
