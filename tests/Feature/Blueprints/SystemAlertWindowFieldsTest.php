<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The start and end of the system-wide location alert on the Find-a-Doc Settings global
 * (UAMS-Web/uams-statamic#75).
 *
 * `uams-web/aether-clinical` reads both handles to decide whether the alert is in its window, and
 * reads each stored value as a moment entered in Central time, so the handles, the time and the
 * timezone are the contract. Neither is required: one alone leaves the other side open.
 *
 * @command php artisan test --compact tests/Feature/Blueprints/SystemAlertWindowFieldsTest.php
 */
it('declares each bound beside the alert as an optional Central date with a time', function (string $handle): void {
    /** @var array{tabs: array<string, array{sections: list<array{fields?: list<array{handle?: string, field?: mixed}>}>}>} $parsed */
    $parsed = Yaml::parseFile(resource_path('blueprints/globals/uams_fad_settings.yaml'));

    $alertSection = null;

    foreach ($parsed['tabs'] as $tab) {
        foreach ($tab['sections'] as $section) {
            // A section may hold only a heading and instructions, with no fields
            $fields = array_column($section['fields'] ?? [], 'field', 'handle');

            if (array_key_exists('location_alert_body', $fields)) {
                $alertSection = $fields;
            }
        }
    }

    expect($alertSection[$handle] ?? null)
        ->toBeArray()
        ->toHaveKey('type', 'date')
        ->toHaveKey('time_enabled', true)
        ->toHaveKey('timezone', 'America/Chicago')
        ->toHaveKey('localizable', false)
        ->not->toHaveKey('validate');
})->with(['location_alert_start', 'location_alert_end'])->coversNothing();
