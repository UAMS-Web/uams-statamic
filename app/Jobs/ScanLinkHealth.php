<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the recurring full link-health scan out of band (UAMS-Web/uams-statamic-archive#1772).
 *
 * Dispatched by the schedule in `routes/console.php` rather than run there with
 * `Schedule::command()`, so the scan leaves the scheduler process immediately instead of
 * occupying it for the length of an estate-wide crawl.
 *
 * It delegates to `link-health:scan` rather than re-orchestrating `LinkExtractor`,
 * `InternalResolver`, `ExternalProber`, `HostThrottle` and `RunStore` itself. A second
 * orchestration would be a second thing to keep in step with UAMS-Web/uams-statamic-archive#1766's, and the two would
 * drift in exactly the way the CI-parity mirrors do.
 *
 * Caveat: on a `sync` connection this runs inline in the scheduler, which is the same shape
 * {@see WarmPubMedSummaries} documents. That is the SAFER of the two states: under
 * `database` with no worker, a dispatched job is written to the table and never executed,
 * silently (UAMS-Web/uams-statamic-archive#2297).
 *
 * Unique until it finishes, because the Link Health utility lets a person ask for a scan
 * too (#174), and a second click must not queue a second crawl of every site.
 *
 * `uniqueFor()` is how long, in seconds, one scan keeps another from being queued should it die
 * unnoticed. A scan that ends or fails releases it itself. It has to outlast the longest scan, or a
 * second one could be queued beside it. So does the queue connection's `retry_after`: past it,
 * another worker takes the same job up while the first still runs.
 *
 * A scan stopped at its time limit has failed. It is not tried again, whatever the worker allows.
 */
#[FailOnTimeout]
#[Timeout(self::LIMIT_SECONDS)]
final class ScanLinkHealth implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * The longest one scan may run, in seconds: five hours. Without it a worker stops the scan
     * after its own limit, which is 60 seconds by default. Shorter than {@see uniqueFor()}, so
     * a second scan is never queued beside a running one.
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
     * Six hours, in seconds. A method rather than the attribute, so that a test runs the line.
     */
    public function uniqueFor(): int
    {
        return 21600;
    }

    public function handle(): void
    {
        $exitCode = Artisan::call('link-health:scan');

        // A non-zero exit is logged rather than thrown. The scan is a report, not a
        // transaction: a failed run should surface where runs are read, and must not put
        // a job in the failed queue that someone has to clear before the next scan.
        if ($exitCode !== 0) {
            Log::warning('Scheduled link-health scan exited non-zero.', ['exit_code' => $exitCode]);
        }
    }

    /**
     * Log a scan that was stopped. It stored no results, so the last report stays as it was.
     *
     * @param  Throwable|null  $exception  What stopped it.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('The full link-health scan was stopped before it finished, so its report is not updated.', [
            'limit_seconds' => self::LIMIT_SECONDS,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
