<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch;

/**
 * The known violation behind each control in `tests/Unit/ArchitectureTest.php`.
 *
 * `arch()` reads only first-party files, so a control cannot point at a vendor class
 * that makes these calls, and no class under `app/` makes them. Each method makes
 * one of the calls the rule forbids, one per method so that a terminating call does
 * not leave the next one unreachable. Nothing calls these methods.
 */
final class ForbiddenCallsFixture
{
    /**
     * Calls `dd()`.
     */
    public function callsDd(): never
    {
        dd('fixture');
    }

    /**
     * Calls `dump()`.
     */
    public function callsDump(): void
    {
        dump('fixture');
    }

    /**
     * Calls `var_dump()`.
     */
    public function callsVarDump(): void
    {
        var_dump('fixture');
    }

    /**
     * Calls `print_r()`.
     */
    public function callsPrintR(): void
    {
        print_r('fixture');
    }

    /**
     * Calls `eval()`.
     */
    public function callsEval(): mixed
    {
        return eval('return 1;');
    }

    /**
     * Calls `exit()`.
     */
    public function callsExit(): never
    {
        exit(1);
    }
}
