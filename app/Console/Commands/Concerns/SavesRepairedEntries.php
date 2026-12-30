<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Listeners\ScanLinksOnPublish;
use Illuminate\Support\Facades\Context;
use Statamic\Entries\Entry;
use Throwable;

/**
 * Saves the entries a repair command changed, one refused save at a time (#2586).
 *
 * A save can be refused by a listener answering `false`, or can throw. The
 * command then names that entry and goes on, so one entry does not keep the later
 * ones from being repaired.
 */
trait SavesRepairedEntries
{
    /** How many entries a listener refused before they were written. */
    private int $entriesRefused = 0;

    /** How many entries threw while saving, which may be after they were written. */
    private int $entriesFailed = 0;

    /**
     * Save one repaired entry, and say so when it could not be saved.
     *
     * The save is marked as a bulk write, so {@see ScanLinksOnPublish} does not
     * queue a link scan for each entry. The nightly scan reads them all.
     *
     * @param  Entry  $entry  The entry, holding its repaired data.
     * @param  string  $label  How to name the entry in the output.
     * @return bool Whether the entry was saved.
     */
    private function saveRepaired(Entry $entry, string $label): bool
    {
        try {
            $saved = Context::scope(static fn (): mixed => $entry->save(), hidden: ['bulk_write' => true]) === true;
        } catch (Throwable $throwable) {
            // Statamic writes the entry before the work that follows a save
            report($throwable);
            $this->entriesFailed++;
            $this->error(\sprintf('Save failed: %s (%s). It may be partly saved.', $label, $throwable->getMessage()));

            return false;
        }

        if (! $saved) {
            $this->entriesRefused++;
            $this->error(\sprintf('Not saved: %s (the save was refused)', $label));
        }

        return $saved;
    }

    /**
     * Report the entries that were refused or failed, and give the command's exit code.
     */
    private function finishRepair(): int
    {
        if ($this->entriesRefused > 0) {
            $this->error(\sprintf(
                '%d %s not saved. Correct what is named above, then run this command again.',
                $this->entriesRefused,
                $this->entriesRefused === 1 ? 'entry was' : 'entries were'
            ));
        }

        if ($this->entriesFailed > 0) {
            $this->error(\sprintf(
                '%d %s while saving and may be partly saved. Check what is named above.',
                $this->entriesFailed,
                $this->entriesFailed === 1 ? 'entry failed' : 'entries failed'
            ));
        }

        return $this->entriesRefused + $this->entriesFailed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
