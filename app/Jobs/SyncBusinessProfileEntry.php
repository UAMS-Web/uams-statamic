<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\GoogleBusinessProfile\Listings\ListingSyncRunner;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;

/**
 * Read current entry data after the save burst and submit it through the shared runner.
 */
#[MaxExceptions(5)]
#[Timeout(60)]
#[Tries(0)]
#[UniqueFor(1800)]
final class SyncBusinessProfileEntry implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $entryId) {}

    public function uniqueId(): string
    {
        return $this->entryId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 60, 120, 300, 600];
    }

    public function handle(ListingSyncRunner $runner): void
    {
        $resume = $runner->run($this->entryId);
        if ($resume !== null) {
            $this->release(max(1, $resume - time()));
        }
    }
}
