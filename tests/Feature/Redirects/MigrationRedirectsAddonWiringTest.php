<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Globals\Variables;
use Statamic\StaticCaching\Middleware\Cache;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Redirects\Http\Middleware\RedirectWordPressQueryPermalinks;
use UAMSWeb\Aether\WordPressMigrationRedirects\Console\Commands\GenerateMigrationRedirects;

/**
 * The site takes its migration redirect command from
 * `uams-web/aether-wordpress-migration-redirects`, and the middleware that serves the
 * `?p=` rules it writes from `uams-web/aether-redirects` (#2200).
 *
 * The add-ons' own suites cover what the classes do. These show what only the site can: that
 * the command runs here, and where the middleware sits among the site's own.
 *
 * @command  php artisan test --compact tests/Feature/Redirects/MigrationRedirectsAddonWiringTest.php
 */
uses(StacheIsolatedTestCase::class);

it('runs the add-on\'s migration redirect command against the `redirects` global', function (): void {
    /** @var Statamic\Globals\GlobalSet $set */
    $set = GlobalSet::make('redirects');
    $set->save();

    /** @var Statamic\Sites\Site $site */
    $site = Site::default();

    /** @var Variables $variables */
    $variables = $set->makeLocalization($site->handle());
    $variables->data(['redirects' => []]);
    $variables->save();

    expect(app(Kernel::class)->all()['content:generate-migration-redirects'] ?? null)
        ->toBeInstanceOf(GenerateMigrationRedirects::class)
        ->and(Artisan::call('content:generate-migration-redirects', ['--dry-run' => true]))->toBe(0);
})->coversNothing();

it('answers a `?p=` link once, ahead of the page cache and the entry access gate', function (): void {
    $group = array_values(mustBeArray(app(Router::class)->getMiddlewareGroups()['statamic.web'] ?? null, 'the statamic.web middleware group'));

    $redirects = array_keys($group, RedirectWordPressQueryPermalinks::class, true);

    expect($redirects)->toHaveCount(1)
        ->and(array_search(Cache::class, $group, true))->toBeGreaterThan($redirects[0])
        ->and(array_search(ProtectEntry::class, $group, true))->toBeGreaterThan($redirects[0]);
})->coversNothing();
