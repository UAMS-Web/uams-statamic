<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The Control Panel login throttle, and `liftCpLoginThrottle()` from `tests/Support/CpSmoke.php`.
 *
 * The browser suite's `loginToCp()` calls `liftCpLoginThrottle()` so that a shard which logs in
 * more than four times a minute is not refused with `Too Many Attempts.` (#2262). The first test
 * shows the limit the browser suite was tripping: four attempts a minute from one address, then
 * 429. The second shows the helper removes it.
 *
 * Each test posts from its own address, so its attempts share no limiter counter with another
 * test or another worker, even though the counter lives in the shared file cache. Each attempt
 * uses its own email, so Laravel's per-email login lockout, which also answers 429, never fires
 * and only the route throttle is measured.
 *
 * @command  php artisan test --compact tests/Feature/Support/CpLoginThrottleLiftTest.php
 */

/**
 * Post one failed Control Panel login from the given address with an email no other attempt uses.
 *
 * @param  TestCase  $test  The running test.
 * @param  string  $address  The client IP address the request comes from.
 * @return int The response status.
 */
function postCpLoginAttemptFrom(TestCase $test, string $address): int
{
    return $test->withServerVariables(['REMOTE_ADDR' => $address])
        ->post('/cp/auth/login', [
            'email' => 'kirk-'.Str::uuid()->toString().'@enterprise.test',
            'password' => 'not-the-password',
        ])
        ->getStatusCode();
}

/**
 * An address no other test run is using, so the limiter counter starts at zero.
 *
 * @return string An IPv6 address with a random interface identifier.
 */
function freshCpLoginAddress(): string
{
    return 'fd00:2262::'.implode(':', str_split(bin2hex(random_bytes(8)), 4));
}

it('refuses the fifth Control Panel login attempt in a minute from one address', function () {
    $address = freshCpLoginAddress();

    $statuses = [];
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $statuses[] = postCpLoginAttemptFrom($this, $address);
    }

    expect(array_slice($statuses, 0, 4))->not->toContain(429)
        ->and($statuses[4])->toBe(429);
})->coversNothing();

it('lets every Control Panel login attempt through once the throttle is lifted', function () {
    liftCpLoginThrottle();
    $address = freshCpLoginAddress();

    $statuses = [];
    for ($attempt = 1; $attempt <= 8; $attempt++) {
        $statuses[] = postCpLoginAttemptFrom($this, $address);
    }

    expect($statuses)->not->toContain(429);
})->coversNothing();
