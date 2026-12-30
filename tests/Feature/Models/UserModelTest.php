<?php

declare(strict_types=1);

use App\Models\User;
use Tests\TestCase;

/**
 * The Eloquent user model's mass-assignment, serialization and cast settings (#867).
 *
 * Statamic serves control-panel users from files, so nothing in the site uses this model yet;
 * these pin what the `eloquent` user driver would read if it were enabled.
 *
 * @command  php artisan test --compact tests/Feature/Models/UserModelTest.php
 */
uses(TestCase::class);

covers(User::class);

it('allows mass assignment of the name, email and password only', function (): void {
    expect((new User)->getFillable())->toBe(['name', 'email', 'password']);
});

it('hides the password and remember token from serialization', function (): void {
    expect((new User)->getHidden())->toBe(['password', 'remember_token']);
});

it('casts the email verification time to a date and hashes the password', function (): void {
    expect((new User)->getCasts())->toMatchArray([
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ]);
});
