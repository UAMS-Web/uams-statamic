<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * The PubMed cache is warmed every day (#2565).
 *
 * A provider's profile reads its citations from the cache only, so a run that is dropped from
 * `routes/console.php` empties them as the cache expires, and nothing reports it.
 *
 * @command  php artisan test --compact tests/Feature/Console/PubMedWarmingScheduleTest.php
 */
uses(TestCase::class);

it('runs `pubmed:warm` once a day from the schedule', function (): void {
    $expressions = collect(app(Schedule::class)->events())
        ->filter(static fn (Event $event): bool => str_contains((string) $event->command, 'pubmed:warm'))
        ->map(static fn (Event $event): string => $event->expression)
        ->values()
        ->all();

    expect($expressions)->toBe(['0 0 * * *']);
})->coversNothing();
