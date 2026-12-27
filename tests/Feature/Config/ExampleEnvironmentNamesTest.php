<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * `.env.example` names what something reads (#2571).
 *
 * A name nothing reads does nothing when a server sets it, so a removed name
 * must not come back. A switch that is missing from the file can only be found
 * by reading the configuration of the add-on that owns it.
 */
uses(TestCase::class);

it('does not name a variable that nothing reads', function (string $name): void {
    expect(File::get(base_path('.env.example')))
        ->toContain('STATAMIC_CUSTOM_LOGO_URL')
        ->not->toContain($name);
})->with([
    'STATAMIC_CUSTOM_LOGO_OUTSIDE_URL',
    'STATAMIC_CUSTOM_LOGO_NAV_URL',
    'GOOGLE_MAPS_API_KEY',
    'US_CENSUS_BUREAU_API_KEY',
    'VITE_APP_NAME',
])->coversNothing();

it('lists each scheduled job\'s switch, commented out with its default', function (string $name): void {
    // A line that is not a comment would set the switch on every server that copies the file
    expect(File::get(base_path('.env.example')))
        ->toMatch('/^#'.$name.'=true\b/m')
        ->not->toMatch('/^'.$name.'=/m');
})->with([
    'LINK_HEALTH_SCAN_ENABLED',
    'HEALTH_TALK_SYNC_ENABLED',
    'PROVIDER_LOCATION_DATE_REFRESH_ENABLED',
    'SCHEDULED_PUBLISHING_SCHEDULE_ENABLED',
    'PEOPLE_PUBLISHING_SCHEDULE_ENABLED',
])->coversNothing();
