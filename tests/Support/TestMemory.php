<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Limits the memory a test may use.
 *
 * The test runs on GitHub set no limit. A fault that adds to a list without end then fills the
 * whole runner, which stops with no result, where a limit fails the one test.
 */
final class TestMemory
{
    /**
     * The limit that applied before.
     */
    private static ?string $before = null;

    /**
     * Allow one gigabyte, which is several times what a test of images takes.
     */
    public static function limit(): void
    {
        self::$before ??= (string) ini_get('memory_limit');
        ini_set('memory_limit', '1G');
    }

    /**
     * Put back the limit that applied before.
     */
    public static function restore(): void
    {
        ini_set('memory_limit', self::$before ?? (string) ini_get('memory_limit'));
        self::$before = null;
    }
}
