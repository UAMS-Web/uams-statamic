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
 * A listener can refuse a save, by throwing or by answering `false`. The command
 * then names that entry and goes on, so one entry does not keep the later ones
 * from being repaired.
 */
trait SavesRepairedEntries
{
    /** How many entries could not be saved. */
    private int $entriesRefused = 0;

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
        $reason = 'the save was refused';

        try {
            $saved = Context::scope(static fn (): mixed => $entry->save(), hidden: ['bulk_write' => true]) === true;
        } catch (Throwable $throwable) {
            $saved = false;
            $reason = $throwable->getMessage();
        }

        if (! $saved) {
            $this->entriesRefused++;
            $this->error(\sprintf('Not saved: %s (%s)', $label, $reason));
        }

        return $saved;
    }

    /**
     * Report the entries that could not be saved, and give the command's exit code.
     */
    private function finishRepair(): int
    {
        if ($this->entriesRefused === 0) {
            return self::SUCCESS;
        }

        $this->error(\sprintf(
            '%d %s not saved. Correct what is named above, then run this command again.',
            $this->entriesRefused,
            $this->entriesRefused === 1 ? 'entry was' : 'entries were'
        ));

        return self::FAILURE;
    }
}
