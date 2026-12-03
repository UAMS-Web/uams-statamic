<?php

declare(strict_types=1);

use Statamic\Facades\User;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Pins the fields of the `user` blueprint (#1694).
 *
 * `user_site` ("Center Affiliation") was added so the blueprint carried everything the old
 * WordPress registration forms collected, and nothing ever read it, so it was removed.
 * This fails if it returns, and confirms the blueprint still resolves with the fields the
 * register and profile pages and the Control Panel rely on.
 *
 * @command  php artisan test --compact tests/Feature/Users/UserBlueprintFieldsTest.php
 */
it('resolves the user blueprint with its fields and without user_site', function (): void {
    $handles = User::blueprint()->fields()->all()->keys()->all();

    expect($handles)->toEqualCanonicalizing(['name', 'email', 'username', 'roles', 'groups', 'avatar'])
        ->and($handles)->not->toContain('user_site');
});
