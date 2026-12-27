<?php

declare(strict_types=1);

use App\Jobs\ScanLinkHealth;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The scheduled link-health scan job: it runs the scan command and logs a non-zero exit
 * instead of failing the job (#255 coverage batch 12).
 *
 * @command  php artisan test --compact tests/Feature/Jobs/ScanLinkHealthJobTest.php
 */
it('runs the link-health scan and logs nothing when it succeeds', function (): void {
    Artisan::shouldReceive('call')->once()->with('link-health:scan')->andReturn(0);
    Log::shouldReceive('warning')->never();

    (new ScanLinkHealth)->handle();
});

it('keeps a second scan from being queued until the first has finished', function (): void {
    // The second interface would let one be queued as soon as the first starts
    $lock = (new ReflectionClass(ScanLinkHealth::class))->getAttributes(UniqueFor::class);

    expect(class_implements(ScanLinkHealth::class))->toHaveKey(ShouldBeUnique::class)
        ->not->toHaveKey(ShouldBeUniqueUntilProcessing::class)
        ->and($lock)->toHaveCount(1)
        ->and($lock[0]->newInstance()->uniqueFor)->toBe(6 * 3600);
});

it('logs a warning with the exit code when the scan exits non-zero, and does not throw', function (int $exitCode): void {
    Artisan::shouldReceive('call')->once()->with('link-health:scan')->andReturn($exitCode);
    Log::shouldReceive('warning')->once()->with('Scheduled link-health scan exited non-zero.', ['exit_code' => $exitCode]);

    (new ScanLinkHealth)->handle();
})->with([
    'a failure' => [1],
    'another code' => [3],
]);
