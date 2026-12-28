<?php

declare(strict_types=1);

use App\Jobs\ScanLinkAnchors;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

covers(ScanLinkAnchors::class);

/**
 * The scheduled scan of the sections links name (UAMS-Web/uams-statamic#176).
 *
 * @command  php artisan test --compact tests/Feature/Jobs/ScanLinkAnchorsJobTest.php
 */
it('runs the scan for sections alone and logs nothing when it succeeds', function (): void {
    Artisan::shouldReceive('call')->once()->with('link-health:scan', ['--anchors' => true])->andReturn(0);
    Log::shouldReceive('warning')->never();

    (new ScanLinkAnchors)->handle();
});

it('logs a warning with the exit code when the scan exits non-zero, and does not throw', function (): void {
    Artisan::shouldReceive('call')->once()->andReturn(3);
    Log::shouldReceive('warning')->once()->with('Scheduled link anchor scan exited non-zero.', ['exit_code' => 3]);

    (new ScanLinkAnchors)->handle();
});

it('is scheduled at its own cadence, apart from the nightly scan', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->getSummaryForDisplay(), ScanLinkAnchors::class));

    expect($event?->expression)->toBe(config('link_health.anchors.cron'))
        ->not->toBe(config('link_health.schedule.cron'));
});

it('is not scheduled when it is switched off, and the nightly scan still is', function (): void {
    config(['link_health.anchors.enabled' => false]);
    app()->instance(Schedule::class, $schedule = new Schedule);
    Illuminate\Support\Facades\Schedule::clearResolvedInstances();

    require base_path('routes/console.php');

    $names = collect($schedule->events())->map(fn ($event): string => (string) $event->getSummaryForDisplay())->implode("\n");

    expect($names)->not->toContain('ScanLinkAnchors')
        ->toContain('ScanLinkHealth');
});
