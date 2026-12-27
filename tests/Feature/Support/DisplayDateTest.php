<?php

declare(strict_types=1);

use App\Support\Dates\DisplayDate;
use Tests\TestCase;

uses(TestCase::class);

covers(DisplayDate::class);

/**
 * The day a stored date is shown as.
 *
 * @command  php artisan test --compact tests/Feature/Support/DisplayDateTest.php
 */
beforeEach(function (): void {
    config(['statamic.system.display_timezone' => 'America/Chicago']);
});

it('moves a stored time to the display time zone', function (): void {
    $date = DisplayDate::from(new DateTimeImmutable('2026-01-15 01:30:00', new DateTimeZone('UTC')));

    expect($date->format('Y-m-d H:i:s T'))->toBe('2026-01-14 19:30:00 CST');
});

it('leaves a date without a time on its day', function (): void {
    $date = DisplayDate::from(new DateTimeImmutable('2026-01-15', new DateTimeZone('UTC')));

    expect($date->format('Y-m-d H:i:s e'))->toBe('2026-01-15 00:00:00 UTC');
});

it('does not change the date it is given', function (): void {
    $stored = new DateTime('2026-01-15 01:30:00', new DateTimeZone('UTC'));

    DisplayDate::from($stored);

    expect($stored->format('Y-m-d H:i:s e'))->toBe('2026-01-15 01:30:00 UTC');
});
