<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Tells a WordPress import apart from every other save (#2213).
 *
 * Some listeners act for an editor who has the entry in front of them, and an import has
 * no editor. Each asks here whether the process saving the entry is the import command.
 *
 * Only the import command counts, not every console process: the scheduler publishes
 * entries that editors wrote, and those saves are treated as theirs.
 */
final class WordPressImportRun
{
    /** The part of the command name that both `artisan` and `please` are given. */
    private const string COMMAND = 'import:wordpress';

    /**
     * Whether this process was started as the WordPress import command.
     */
    public static function isCurrentProcess(): bool
    {
        // A web request can carry an `argv` of its own, so its contents are not read
        if (! app()->runningInConsole()) {
            return false;
        }

        $arguments = $_SERVER['argv'] ?? null;

        if (! \is_array($arguments)) {
            return false;
        }

        return array_any(
            $arguments,
            static fn (mixed $argument): bool => \is_string($argument) && str_contains($argument, self::COMMAND),
        );
    }
}
