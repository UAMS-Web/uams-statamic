<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Runs the recurring scan of the sections that links name (UAMS-Web/uams-statamic#176).
 *
 * Apart from {@see ScanLinkHealth} because it reads whole pages, so it has its own schedule and its
 * own switch in `link_health.anchors`.
 */
final class ScanLinkAnchors implements ShouldQueue
{
    use Queueable;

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
}
