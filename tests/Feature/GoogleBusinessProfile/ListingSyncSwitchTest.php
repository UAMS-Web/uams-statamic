<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Dotenv\Loader\Loader;
use Dotenv\Parser\Parser;
use Dotenv\Store\StringStore;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Bus;
use Tests\Support\ListingSyncSwitchTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncListingEntry;

/**
 * Proves the site turns the listing sync on (#2004).
 *
 * `uams-web/aether-listings-management` queues a sync from entry events only
 * where `aether-listings-management.sync.enabled` is on, and defaults it off.
 * `config/aether-listings-management.php` turns it on unless
 * `BUSINESS_PROFILE_SYNC_ENABLED` is false. These save real entries through
 * Statamic with that variable unset, so a release that drops the listener, or
 * a config that leaves the switch off, fails here.
 * `ListingSyncSwitchedOffTest` is the same save with the switch off.
 *
 * Its subject is the site's config file, and the listener it drives is the
 * add-on's, so it covers no class here.
 *
 * @command  php artisan test --compact tests/Feature/GoogleBusinessProfile/ListingSyncSwitchTest.php
 */
uses(ListingSyncSwitchTestCase::class);

it('turns the sync on when the environment does not set it, and off when it says false', function (): void {
    /** @var array{sync: array{enabled: mixed}} $unset */
    $unset = require config_path('aether-listings-management.php');

    putenv(ListingSyncSwitchTestCase::SWITCH.'=false');
    $_ENV[ListingSyncSwitchTestCase::SWITCH] = $_SERVER[ListingSyncSwitchTestCase::SWITCH] = 'false';

    /** @var array{sync: array{enabled: mixed}} $off */
    $off = require config_path('aether-listings-management.php');

    // The application under test booted with the variable unset
    expect(config('aether-listings-management.sync.enabled'))->toBeTrue()
        ->and($unset['sync']['enabled'])->toBeTrue()
        ->and($off['sync']['enabled'])->toBeFalse();
})->coversNothing();

it('lists every sync key the add-on defines, so none is lost', function (): void {
    // The site's `sync` array replaces the add-on's whole array, so a key left out of it is gone
    $addOnConfig = require base_path('vendor/uams-web/aether-listings-management/config/aether-listings-management.php');
    $addOnSync = mustBeArray(mustBeArray($addOnConfig, 'add-on config')['sync'] ?? null, 'add-on sync');
    $siteSync = mustBeArray(config('aether-listings-management.sync'), 'site sync');

    expect(array_keys($siteSync))->toEqualCanonicalizing(array_keys($addOnSync))
        ->and(array_keys(mustBeArray($siteSync['queue'] ?? null, 'site sync queue')))
        ->toEqualCanonicalizing(array_keys(mustBeArray($addOnSync['queue'] ?? null, 'add-on sync queue')))
        ->and($siteSync['per_minute'])->toBe($addOnSync['per_minute']);
})->coversNothing();

it('queues one sync for a saved location and one for a saved provider', function (): void {
    Bus::fake([SyncListingEntry::class]);

    $this->saveListingEntry('clinical_locations', 'west');
    $this->saveListingEntry('people', 'jane');

    Bus::assertDispatchedTimes(SyncListingEntry::class, 2);
    Bus::assertDispatchedTimes(static fn (SyncListingEntry $job): bool => $job->entryId === 'clinical_locations-west', 1);
    Bus::assertDispatchedTimes(static fn (SyncListingEntry $job): bool => $job->entryId === 'people-jane', 1);
})->coversNothing();

it('keeps a switch it sets when the env file set the variable at an earlier boot', function (): void {
    // What a boot does: load the env file through the process's one repository
    $boot = static fn () => new Dotenv(new StringStore(ListingSyncSwitchTestCase::SWITCH.'=true'), new Parser, new Loader, Env::getRepository())->load();
    $previous = getenv(ListingSyncSwitchTestCase::SWITCH);

    try {
        // An earlier test boots with the variable unset, so the file sets it
        ListingSyncSwitchTestCase::setSwitch(null);
        $boot();
        $fromFile = Env::get(ListingSyncSwitchTestCase::SWITCH);

        // A later test sets it off, and the next boot loads the file again
        ListingSyncSwitchTestCase::setSwitch('false');
        $boot();

        expect($fromFile)->toBeTrue()
            ->and(Env::get(ListingSyncSwitchTestCase::SWITCH))->toBeFalse();
    } finally {
        ListingSyncSwitchTestCase::setSwitch($previous === false ? null : $previous);
    }
})->coversNothing();
