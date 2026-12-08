<?php

declare(strict_types=1);

use Tests\Fixtures\Arch\ForbiddenCallsFixture;

/**
 * Debugging and process-ending calls that shipped code must not make.
 *
 * Each is a leftover from a debugging session rather than application behavior:
 * `dd()` and `exit()` end the request, and the dump functions print into the
 * response. `eval()` runs a string as code. `die()` is not listed: Pint's
 * `no_alias_language_construct_call` rewrites it to `exit()`, which is.
 */
const ARCH_FORBIDDEN_CALLS = ['dd', 'dump', 'var_dump', 'print_r', 'eval', 'exit'];

arch('shipped code makes no debugging or process-ending call')
    ->expect('App')
    ->not->toUse(ARCH_FORBIDDEN_CALLS);

// Controls: `arch()` is static and passes when its matcher sees nothing, so each
// forbidden name is shown being found where it is known to be used. A control that
// fails means the rule above can no longer see that call.
foreach (ARCH_FORBIDDEN_CALLS as $forbiddenCall) {
    arch("the forbidden-call rule sees `{$forbiddenCall}` where it is used")
        ->expect(ForbiddenCallsFixture::class)
        ->toUse($forbiddenCall);
}
