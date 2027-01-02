<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Tests\Support\WorkerMemory;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Guards the release of memory between test classes (UAMS-Web/uams-statamic#2843).
 *
 * @command  php artisan test --compact tests/Feature/WorkerMemoryReleaseTest.php
 */

/**
 * Free 200 MB of small values in a new process, then start the named test classes.
 *
 * A new process, because what a release can return depends on what ran before.
 *
 * @param  list<string>  $before  The classes started before the values are freed.
 * @return array{idle: int, released: int} Megabytes idle before, and released by, the last start.
 */
function releasedMemory(array $before, string $class): array
{
    $script = <<<'PHP'
        require $argv[1];
        foreach (array_slice($argv, 3) as $before) {
            Tests\Support\WorkerMemory::releaseFor($before);
        }
        // Small values, as rendered content leaves behind: PHP returns a large one on its own
        $values = array_map(static fn (int $i): string => str_repeat('x', 400).$i, range(1, 500_000));
        unset($values);
        $held = memory_get_usage(true);
        $idle = $held - memory_get_usage();
        Tests\Support\WorkerMemory::releaseFor($argv[2]);
        echo $idle >> 20, ' ', ($held - memory_get_usage(true)) >> 20;
        PHP;

    $process = new Process([PHP_BINARY, '-d', 'memory_limit=1G', '-r', $script, '--', base_path('vendor/autoload.php'), $class, ...$before]);

    $output = $process->mustRun()->getOutput();

    if (preg_match('/^(\d+) (\d+)$/', $output, $matches) !== 1) {
        throw new RuntimeException("The process printed [{$output}], not two sizes.");
    }

    return ['idle' => (int) $matches[1], 'released' => (int) $matches[2]];
}

it('releases the memory earlier tests freed when a class starts', function (): void {
    $memory = releasedMemory(['FirstTest'], 'SecondTest');

    // The premise: freeing the values did not release them
    expect($memory['idle'])->toBeGreaterThan(190)
        ->and($memory['released'])->toBeGreaterThan(190);
})->coversNothing();

it('does not release again within a class', function (): void {
    $memory = releasedMemory(['SecondTest'], 'SecondTest');

    expect($memory['idle'])->toBeGreaterThan(190)
        ->and($memory['released'])->toBe(0);
})->coversNothing();

it('is called for the running class when a test boots', function (): void {
    expect((new ReflectionProperty(WorkerMemory::class, 'class'))->getValue())->toBe($this::class);
})->coversNothing();
