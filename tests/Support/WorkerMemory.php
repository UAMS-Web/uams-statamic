<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Keeps a test worker from reserving ever more memory (UAMS-Web/uams-statamic#2843).
 *
 * A test that renders real content fills hundreds of megabytes with small values. When
 * they are freed, PHP keeps the pages they were in for values of the same size, so the
 * next large test needs new pages although most of the reserved memory is empty. Releasing
 * those pages lets the next test use them again. It does not make the process small: a
 * page next to a value still in use stays reserved.
 *
 * A release walks the whole heap, which took about 120 ms on a CI runner. Once per test
 * class kept the reserve within about 10% of the largest test's use; once per test did
 * little better and took about a minute per worker.
 */
final class WorkerMemory
{
    /**
     * The idle memory, in bytes, below which a release is not worth its time.
     */
    private const int IDLE_LIMIT = 128 * 1024 * 1024;

    /**
     * The test class the last call was for.
     */
    private static string $class = '';

    /**
     * Release the pages earlier test classes left empty, on the first call for a class.
     *
     * @param  string  $class  The test class that is about to run.
     */
    public static function releaseFor(string $class): void
    {
        if ($class === self::$class) {
            return;
        }

        self::$class = $class;

        if (memory_get_usage(true) - memory_get_usage() >= self::IDLE_LIMIT) {
            gc_mem_caches();
        }
    }
}
