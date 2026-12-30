<?php

declare(strict_types=1);

namespace Tests\Support;

use ErrorException;

/**
 * Fails a test that causes a PHP warning, in a test file that starts no app.
 *
 * The app turns a warning into an exception. Without it, PHPUnit only notes the warning and the
 * test still passes.
 */
final class TestWarnings
{
    /**
     * Turn every warning and notice into an exception.
     */
    public static function refuse(): void
    {
        set_error_handler(function (int $level, string $message, string $file, int $line): bool {
            // Leave out one that the code holds back on purpose
            if ((error_reporting() & $level) === 0) {
                return false;
            }

            throw new ErrorException($message, 0, $level, $file, $line);
        });
    }

    /**
     * Put back what happened to warnings before.
     */
    public static function restore(): void
    {
        restore_error_handler();
    }
}
