<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Jobs\SyncBusinessProfileEntry;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntryScheduleReached;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Notifications\ReviewListingLookup;

/**
 * Queue listing work after a relevant save or scheduled publication.
 */
final class DispatchListingSync
{
    public function handle(EntrySaved|EntryScheduleReached $event): void
    {
        $entry = $event->entry;
        if (! $entry instanceof Entry || ! in_array($entry->collectionHandle(), ['people', 'clinical_locations'], true) || $entry->status() !== 'published') {
            return;
        }

        $id = $entry->id();
        $modes = Values::arr(config('aether-listings-management.modes'));
        if (! \is_string($id) || $id === '' || array_intersect(array_filter($modes, is_string(...)), ['dry-run', 'live']) === [] || ! interface_exists(ReviewListingLookup::class)) {
            return;
        }

        $queue = Queue::connection();
        if ($queue instanceof SyncQueue || $queue instanceof NullQueue) {
            Log::warning('Listing sync needs a queue connection that stores jobs for a worker.');

            return;
        }

        SyncBusinessProfileEntry::dispatch($id)->delay(20)->afterCommit();
    }
}
