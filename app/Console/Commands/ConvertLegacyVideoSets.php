<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SavesRepairedEntries;
use App\Support\LegacyVideoSetConverter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry;

/**
 * Converts stored legacy Bard `video` set blocks to the platform-specific
 * `youtube` / `vimeo` / `box` sets (UAMS-Web/uams-statamic-archive#834), routing by the `video_url` host.
 *
 * Run with `--dry-run` first to preview. Blocks whose host matches no known
 * platform are left untouched and reported so they can be handled by hand.
 */
#[Description('Convert stored legacy Bard `video` set blocks to youtube/vimeo/box sets (UAMS-Web/uams-statamic-archive#834)')]
#[Signature('content:convert-legacy-video-sets {--dry-run : Report the changes without saving}')]
class ConvertLegacyVideoSets extends Command
{
    use SavesRepairedEntries;

    /**
     * Walk every entry, converting legacy video set blocks in place.
     */
    public function handle(): int
    {
        // A VALUE_NONE option is already a bool, so dropping the cast changes nothing.
        // @pest-mutate-ignore: RemoveBooleanCast
        $dryRun = (bool) $this->option('dry-run');
        $blocksConverted = 0;
        $blocksSkipped = 0;
        $entriesChanged = 0;

        foreach (Entry::all() as $entry) {
            // Guard the collection's mixed element type down to an Entry. Entry::all()
            // yields only entries, so forcing the check true, or breaking out of the
            // loop where it would skip one, changes nothing.
            // @pest-mutate-ignore: InstanceOfToTrue, ContinueToBreak
            if (! $entry instanceof EntryModel) {
                continue;
            }

            $rawData = $entry->data();

            // data() always returns a Collection, so forcing the instanceof true
            // changes nothing.
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($rawData instanceof Collection) {
                $entryData = $rawData->all();
            } else {
                // Never reached, since data() always returns a Collection, so negating
                // this fallback changes nothing.
                // @pest-mutate-ignore: TernaryNegated
                $entryData = \is_array($rawData) ? $rawData : [];
            }

            [$data, $converted, $skipped] = LegacyVideoSetConverter::apply($entryData);
            $blocksSkipped += $skipped;

            if ($converted === 0) {
                continue;
            }

            $id = $entry->id();

            // An entry id is always a string, so the cast and the empty fallback are
            // never what decides the printed label.
            // @pest-mutate-ignore: RemoveStringCast, EmptyStringToNotEmpty
            $label = \is_scalar($id) ? (string) $id : '';

            if (! $dryRun) {
                $entry->data($data);

                if (! $this->saveRepaired($entry, $label)) {
                    continue;
                }
            }

            $blocksConverted += $converted;
            $entriesChanged++;

            $this->line(sprintf(
                '%s %s (%d block%s)',
                $dryRun ? '[dry-run]' : 'Converted',
                $label,
                $converted,
                $converted === 1 ? '' : 's'
            ));
        }

        $this->info(sprintf(
            '%s %d block(s) across %d %s.',
            $dryRun ? 'Would convert' : 'Converted',
            $blocksConverted,
            $entriesChanged,
            $entriesChanged === 1 ? 'entry' : 'entries'
        ));

        if ($blocksSkipped > 0) {
            $this->warn(sprintf('Skipped %d video block(s) with an unrecognized host — convert these by hand.', $blocksSkipped));
        }

        return $this->finishRepair();
    }
}
