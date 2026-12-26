<?php

declare(strict_types=1);

use Statamic\Facades\OAuth;
use Tests\TestCase;

use function Pest\Laravel\get;

uses(TestCase::class);

/**
 * Single sign-on comes from `uams-web/aether-sso`, so the site keeps no OAuth configuration of its
 * own (#2320). `statamic:install` publishes Statamic's default at `config/statamic/oauth.php` after
 * a Composer install, and that path is ignored.
 *
 * @command  php artisan test --compact tests/Feature/Auth/SingleSignOnConfigurationTest.php
 */
it('loads the Control Panel login page without an OAuth configuration of the site\'s own', function (): void {
    get('/cp/auth/login')->assertOk();
})->coversNothing();

it('leaves Statamic\'s own OAuth off, with no provider', function (): void {
    expect(OAuth::enabled())->toBeFalse()
        ->and(OAuth::providers())->toBeEmpty();
})->coversNothing();
