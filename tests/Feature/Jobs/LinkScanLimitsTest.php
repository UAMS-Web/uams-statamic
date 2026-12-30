<?php

declare(strict_types=1);

use App\Jobs\ScanLinkAnchors;
use App\Jobs\ScanLinkHealth;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class);

covers(ScanLinkHealth::class, ScanLinkAnchors::class);

/**
 * The time limit, queue connection and failure log of the two full link scans (#2532).
 *
 * @command  php artisan test --compact tests/Feature/Jobs/LinkScanLimitsTest.php
 */
dataset('link scans', [
    'the nightly scan' => [ScanLinkHealth::class, 'The full link-health scan was stopped before it finished, so its report is not updated.'],
    'the scan for page sections' => [ScanLinkAnchors::class, 'The link anchor scan was stopped before it finished, so its report is not updated.'],
]);

it('puts its own time limit in the payload a worker reads', /** @param class-string<ScanLinkHealth|ScanLinkAnchors> $job */ function (string $job): void {
    // A worker takes a job's limit from the queued payload, and uses its own only without one
    $queue = new class extends SyncQueue
    {
        /**
         * @return array<array-key, mixed>
         */
        public function payloadOf(object $job): array
        {
            return mustBeArray(json_decode($this->createPayload($job, 'default'), true), 'the payload');
        }
    };
    $queue->setContainer(app());

    expect($queue->payloadOf(new $job))
        ->toHaveKey('timeout', 5 * 3600)
        ->toHaveKey('failOnTimeout', true);
})->with('link scans');

it('stops the nightly scan before its lock lets another be queued', function (): void {
    $scan = new ScanLinkHealth;

    expect($scan->timeout)->toBeLessThan($scan->uniqueFor());
});

it('goes to the default connection unless one is set', /** @param class-string<ScanLinkHealth|ScanLinkAnchors> $job */ function (string $job, string $message, mixed $setting, ?string $connection): void {
    config(['link_health.queue_connection' => $setting]);

    expect((new $job)->connection)->toBe($connection);
})->with('link scans')->with([
    'unset' => [null, null],
    'empty' => ['', null],
    'set' => ['link-scans', 'link-scans'],
]);

it('queues a scan someone asks for on the connection that is set', function (): void {
    Queue::fake();
    config(['link_health.queue_connection' => 'link-scans']);

    ScanLinkHealth::dispatch();

    Queue::assertPushed(ScanLinkHealth::class, fn (ScanLinkHealth $scan): bool => $scan->connection === 'link-scans');
});

it('logs the limit when a scan is stopped, and starts no other', /** @param class-string<ScanLinkHealth|ScanLinkAnchors> $job */ function (string $job, string $message): void {
    Artisan::shouldReceive('call')->never();
    Log::shouldReceive('error')->once()->with($message, ['limit_seconds' => 18000, 'exception' => 'It has timed out.']);

    (new $job)->failed(new RuntimeException('It has timed out.'));
})->with('link scans');

it('logs a stopped scan when the worker gives no reason', /** @param class-string<ScanLinkHealth|ScanLinkAnchors> $job */ function (string $job, string $message): void {
    Log::shouldReceive('error')->once()->with($message, ['limit_seconds' => 18000, 'exception' => null]);

    (new $job)->failed(null);
})->with('link scans');
