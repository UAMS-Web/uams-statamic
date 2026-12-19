<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Tests\Support\ListingSyncSwitchedOffTestCase;
use UAMSWeb\Aether\People\ListingsManagement\Listings\SyncListingEntry;

/**
 * The save in `ListingSyncSwitchTest` with `BUSINESS_PROFILE_SYNC_ENABLED=false` (#2004).
 *
 * The add-on registers its entry listener at boot, so this file boots the
 * application with the switch off rather than changing the config mid-test.
 * Like `ListingSyncSwitchTest`, it covers no class here.
 *
 * @command  php artisan test --compact tests/Feature/GoogleBusinessProfile/ListingSyncSwitchedOffTest.php
 */
uses(ListingSyncSwitchedOffTestCase::class);

it('queues no sync for a saved location or provider when the switch is off', function (): void {
    Bus::fake([SyncListingEntry::class]);

    $this->saveListingEntry('clinical_locations', 'west');
    $this->saveListingEntry('people', 'jane');

    Bus::assertNotDispatched(SyncListingEntry::class);
    expect(config('aether-listings-management.sync.enabled'))->toBeFalse();
})->coversNothing();
