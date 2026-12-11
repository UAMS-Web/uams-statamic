<?php

declare(strict_types=1);

use Statamic\Facades\User;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Pins the fields of the `user` blueprint (#1694, #1901).
 *
 * `user_site` ("Center Affiliation") and `username` were added so the blueprint carried
 * everything the old WordPress registration forms collected. Nothing read either one, and
 * members sign up and sign in with the email address alone (#1695), so both were removed.
 * This fails if either returns, and confirms the blueprint still resolves with the fields
 * the register and profile pages and the Control Panel rely on.
 *
 * @command  php artisan test --compact tests/Feature/Users/UserBlueprintFieldsTest.php
 */
it('resolves the user blueprint with its fields and without user_site or username', function (): void {
    $handles = User::blueprint()->fields()->all()->keys()->all();

    expect($handles)->toEqualCanonicalizing(['name', 'email', 'roles', 'groups', 'avatar'])
        ->and($handles)->not->toContain('user_site')
        ->and($handles)->not->toContain('username');
});
