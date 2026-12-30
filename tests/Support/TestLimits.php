<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Limits the memory and the time one test may use.
 *
 * The test runs on GitHub set neither. A fault that adds to a list without end then fills the whole
 * runner, which stops with no result, and one that only loops keeps it busy for many minutes. With
 * a limit, either one fails the one test.
 */
final class TestLimits
{
    /**
     * The memory limit that applied before.
     */
    private static ?string $memory = null;

    /**
     * Allow one gigabyte and one minute, which is several times what a test of images takes.
     */
    public static function apply(): void
    {
        self::$memory ??= (string) ini_get('memory_limit');
        ini_set('memory_limit', '1G');
        set_time_limit(60);
    }

    /**
     * Put back the memory limit that applied before, and allow any time.
     */
    public static function restore(): void
    {
        ini_set('memory_limit', self::$memory ?? (string) ini_get('memory_limit'));
        self::$memory = null;
        set_time_limit(0);
    }
}
