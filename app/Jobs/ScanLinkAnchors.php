<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the recurring scan of the sections that links name (UAMS-Web/uams-statamic#176).
 *
 * Apart from {@see ScanLinkHealth} because it reads whole pages, so it has its own schedule and its
 * own switch in `link_health.anchors`.
 *
 * A scan stopped at its time limit has failed. It is not tried again, whatever the worker allows.
 */
#[FailOnTimeout]
#[Timeout(self::LIMIT_SECONDS)]
final class ScanLinkAnchors implements ShouldQueue
{
    use Queueable;

    /**
     * The longest one scan may run, in seconds: five hours. Without it a worker stops the scan
     * after its own limit, which is 60 seconds by default. The weekly
     * scan reads whole pages, so it takes longer than the nightly one.
     */
    public const int LIMIT_SECONDS = 18000;

    /**
     * Send the job to the connection the scans are set to use, or to the default one.
     */
    public function __construct()
    {
        $connection = config('link_health.queue_connection');

        $this->onConnection(is_string($connection) && $connection !== '' ? $connection : null);
    }

    /**
     * Run the scan, and log a failed one rather than fail the job, as the status scan does.
     */
    public function handle(): void
    {
        $exitCode = Artisan::call('link-health:scan', ['--anchors' => true]);

        if ($exitCode !== 0) {
            Log::warning('Scheduled link anchor scan exited non-zero.', ['exit_code' => $exitCode]);
        }
    }

    /**
     * Log a scan that was stopped. It stored no results, so the last report stays as it was.
     *
     * @param  Throwable|null  $exception  What stopped it.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('The link anchor scan was stopped before it finished, so its report is not updated.', [
            'limit_seconds' => self::LIMIT_SECONDS,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
