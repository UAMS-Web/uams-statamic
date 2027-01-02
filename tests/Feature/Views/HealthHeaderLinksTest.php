<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\GlobalSet;
use Statamic\Globals\Variables;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Guards the health site's header links, which open in the same tab as they do on WordPress
 * (UAMS-Web/aether-submodule-content#199).
 *
 * @command  php artisan test --compact tests/Feature/Views/HealthHeaderLinksTest.php
 */
it('opens each health header link in the same tab', function (string $address): void {
    $settings = GlobalSet::find('uams_multisite_settings')?->in('health');

    if (! $settings instanceof Variables) {
        ContentSubmodule::reportMissing("the health site's settings");
    }

    $html = (string) Antlers::parse('{{ partial:layout/header/navbar/resource-nav }}', [
        'uams_multisite_settings' => [
            'global_header_resource_navigation' => $settings->get('global_header_resource_navigation'),
            'global_header_resource_navigation_icon' => $settings->get('global_header_resource_navigation_icon'),
        ],
    ], true);

    $found = preg_match('#<a\b[^>]*href="'.preg_quote($address, '#').'"[^>]*>#', $html, $link);

    expect($found)->toBe(1)
        ->and($link[0] ?? '')->not->toContain('target=');
})->with([
    'UAMS.edu' => 'https://www.uams.edu/',
    'MyChart' => 'https://mychart.uamshealth.com/',
    'Giving' => 'https://giving.uams.edu/',
    'the emergency room' => 'https://uamshealth.com/location/uams-emergency-room/',
])->coversNothing();
