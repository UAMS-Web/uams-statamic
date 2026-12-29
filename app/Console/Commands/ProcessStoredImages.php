<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Assets\EmbeddedImageDetailsCopier;
use App\Services\Assets\StoredImageProcessor;
use App\Statamic\Eloquent\Assets\Asset;
use Generator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use RuntimeException;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Glide;
use Throwable;

/**
 * Processes the images that were stored before uploads were processed.
 *
 * It does what an upload does: it copies the embedded details to the asset, then converts,
 * optimizes and cleans the file. It fills only fields that are empty. It can be run again at any
 * time, and a second run changes nothing.
 *
 * @command php artisan assets:process-images
 */
#[Description('Convert, optimize and clean the images already stored. Prints what would change unless --write is given')]
#[Signature('assets:process-images
                            {--write : Store the changes instead of only printing them}')]
class ProcessStoredImages extends Command
{
    /**
     * Execute the console command.
     *
     * @param  StoredImageProcessor  $processor  Processes each file.
     * @param  EmbeddedImageDetailsCopier  $copier  Reads the details to copy to each asset.
     * @return int SUCCESS, or FAILURE when any image could not be processed.
     */
    public function handle(StoredImageProcessor $processor, EmbeddedImageDetailsCopier $copier): int
    {
        $write = $this->option('write') === true;
        $totals = ['images' => 0, 'changed' => 0, 'failed' => 0, 'saved' => 0];

        // Go by the files, since a file can be stored with no record of its own
        foreach ($this->images($processor) as $id => $asset) {
            $totals['images']++;

            try {
                $this->processImage($id, $asset, $processor, $copier, $write, $totals);
            } catch (Throwable $throwable) {
                // Go on with the next image, and leave this one's file as it is
                $totals['failed']++;
                $this->error(sprintf('  %s: %s', $id, $throwable->getMessage()));
            }
        }

        // Say what the run did, or would do
        $this->info(sprintf(
            '%s %d of %d images, %s smaller in all.%s',
            $write ? 'Changed' : 'Would change',
            $totals['changed'],
            $totals['images'],
            Number::fileSize($totals['saved'], 1),
            $write ? '' : ' Nothing was stored. Run it with --write to store the changes.'
        ));

        // Report failures, which the log describes in full
        if ($totals['failed'] > 0) {
            $this->error(sprintf('%d images could not be processed.', $totals['failed']));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * List the images in the configured containers, one at a time, since there can be tens of thousands.
     *
     * @param  StoredImageProcessor  $processor  Tells an image from another kind of file.
     * @return Generator<string, Asset> Each image, by its ID.
     */
    private function images(StoredImageProcessor $processor): Generator
    {
        foreach (Config::array('image_optimization.containers') as $handle) {
            $container = \is_string($handle) ? AssetContainer::find($handle) : null;

            $disk = $container instanceof StatamicAssetContainer ? $container->diskHandle() : null;

            // A site need not have every container
            if (! $container instanceof StatamicAssetContainer || ! \is_string($disk)) {
                continue;
            }

            // Read the disk itself, since Statamic's own list of files can be out of date
            foreach (Storage::disk($disk)->allFiles() as $path) {
                $asset = $container->makeAsset($path);

                // Leave other kinds of file alone
                if ($asset instanceof Asset && $processor->handles($asset)) {
                    yield "{$handle}::{$path}" => $asset;
                }
            }
        }
    }

    /**
     * Copy one image's details, process its file and print the result.
     *
     * @param  string  $id  The image's asset ID, to print.
     * @param  Asset  $asset  The image.
     * @param  StoredImageProcessor  $processor  Processes the file.
     * @param  EmbeddedImageDetailsCopier  $copier  Reads the details to copy.
     * @param  bool  $write  Whether to store the changes.
     * @param  array{images: int, changed: int, failed: int, saved: int}  $totals  The counts so far.
     */
    private function processImage(
        string $id,
        Asset $asset,
        StoredImageProcessor $processor,
        EmbeddedImageDetailsCopier $copier,
        bool $write,
        array &$totals
    ): void {
        // Save the details first, since the next step removes most of them from the file
        $updates = $copier->updatesFor($asset);

        if ($write && $updates !== []) {
            foreach ($updates as $field => $value) {
                $asset->set($field, $value);
            }

            $asset->save();
        }

        $outcome = $processor->process($asset, $write);

        // Hand a failure to the caller, which counts it
        if ($outcome['error'] !== null) {
            throw new RuntimeException($outcome['error']);
        }

        // Say nothing about an image that is already as it should be
        if ($updates === [] && $outcome['changes'] === []) {
            return;
        }

        // Remove the resized copies made from the old file
        if ($write && $outcome['changes'] !== []) {
            Glide::clearAsset($asset);
        }

        $totals['changed']++;
        $totals['saved'] += $outcome['before'] - $outcome['after'];

        $this->line(sprintf(
            '  %s: %s, %s to %s%s',
            $id,
            implode(', ', $outcome['changes']) ?: 'file unchanged',
            Number::fileSize($outcome['before'], 1),
            Number::fileSize($outcome['after'], 1),
            $updates === [] ? '' : ', copies '.implode(', ', array_keys($updates))
        ));
    }
}
