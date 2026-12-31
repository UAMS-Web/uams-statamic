<?php

declare(strict_types=1);

namespace App\Services\Assets;

use App\Statamic\Eloquent\Assets\Asset;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Prepares an asset's stored image for the public site.
 *
 * It converts the image to sRGB, turns it upright, limits its size, optimizes it, and removes
 * the embedded details that should not be public, once the asset has a copy of them.
 */
class StoredImageProcessor
{
    /**
     * The extensions this applies to. The steps tell the format from the contents.
     *
     * @var list<string>
     */
    private const array EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

    /**
     * Create the processor with a class for each step.
     *
     * @param  ImageNormalizer  $normalizer  Converts, turns and shrinks the picture.
     * @param  ImageOptimizer  $optimizer  Runs the program for the format.
     * @param  ImageFileCleaner  $cleaner  Removes the embedded details.
     * @param  KeptImageDetails  $keptDetails  Builds the block of details that stays.
     * @param  EmbeddedImageDetailsReader  $detailsReader  Merges the details from every block.
     * @param  EmbeddedImageDetailsCopier  $detailsCopier  Finds the details the asset has no copy of.
     */
    public function __construct(
        private readonly ImageNormalizer $normalizer,
        private readonly ImageOptimizer $optimizer,
        private readonly ImageFileCleaner $cleaner,
        private readonly KeptImageDetails $keptDetails,
        private readonly EmbeddedImageDetailsReader $detailsReader,
        private readonly EmbeddedImageDetailsCopier $detailsCopier
    ) {}

    /**
     * Whether an asset is an image in one of the configured containers.
     *
     * @param  Asset  $asset  The asset.
     */
    public function handles(Asset $asset): bool
    {
        // Handles are strings on both sides, so a loose comparison gives the same answer
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: TrueToFalse
        $isListed = \in_array($asset->containerHandle(), Config::array('image_optimization.containers'), true);

        return $isListed && $asset->extensionIsOneOf(self::EXTENSIONS);
    }

    /**
     * Process an asset's stored image, and store the result when it differs.
     *
     * It never throws. A step that fails is logged with the asset's ID, and the image is kept as
     * it was or stored without that step.
     *
     * The outcome gives the size before and after in bytes, what changed in the file, the fields
     * details were copied to, the programs that were stopped because they took too long, and why
     * it failed if it did.
     *
     * @param  Asset  $asset  The asset.
     * @param  bool  $store  Whether to store the result. False only reports it.
     * @return array{before: int, after: int, changes: list<string>, copied: list<string>, stopped: list<string>, error: string|null}
     */
    public function process(Asset $asset, bool $store = true): array
    {
        $directory = null;

        try {
            // Work on copies in a private directory, so the stored file stays whole until the end
            $directory = $this->makeTemporaryDirectory();

            // Stop here when the details cannot be copied, since the file has the only copy of them
            $copied = $this->copyDetails($asset, $store);
            $original = "{$directory}/original";
            $this->copyFromDisk($asset, $original);

            [$result, $changes, $stopped] = $this->prepare($asset, $original, $directory);

            // Store the result, and put the original back if that does not finish
            if ($store && $changes !== []) {
                try {
                    $this->replaceFile($asset, $result);
                } catch (Throwable $throwable) {
                    $this->replaceFile($asset, $original);

                    throw $throwable;
                }
            }

            return [
                'before' => File::size($original),
                'after' => File::size($result),
                'changes' => $changes,
                'copied' => $copied,
                'stopped' => $stopped,
                'error' => null,
            ];
        } catch (Throwable $throwable) {
            // Name the asset, so the image can be found and replaced by hand
            Log::warning('An image could not be processed, so it was kept as uploaded, with its embedded details.', [
                'asset' => $asset->id(),
                'error' => $throwable->getMessage(),
            ]);

            return [
                'before' => 0,
                'after' => 0,
                'changes' => [],
                'copied' => [],
                'stopped' => [],
                'error' => $throwable->getMessage(),
            ];
        } finally {
            // Remove the copies
            if ($directory !== null) {
                File::deleteDirectory($directory);
            }
        }
    }

    /**
     * Copy the embedded details the asset has an empty field for.
     *
     * @param  Asset  $asset  The asset.
     * @param  bool  $store  Whether to save them. False only reports them.
     * @return list<string> The handles of the fields.
     */
    private function copyDetails(Asset $asset, bool $store): array
    {
        $details = $this->detailsCopier->updatesFor($asset);

        // An upload has usually had them copied already
        if ($store && $details !== []) {
            foreach ($details as $field => $value) {
                $asset->set($field, $value);
            }

            // Report a save that was stopped, which does not throw
            if ($asset->save() === false) {
                throw new RuntimeException('The embedded details could not be saved on the asset.');
            }
        }

        return array_keys($details);
    }

    /**
     * Run the steps on a copy, and choose the file to store.
     *
     * @param  Asset  $asset  The asset, for its container and its ID.
     * @param  string  $original  Absolute path of the image as it is stored.
     * @param  string  $directory  Absolute path of the directory for further copies.
     * @return array{string, list<string>, list<string>} The path of the file to store, what changed in it, and the programs that were stopped.
     */
    private function prepare(Asset $asset, string $original, string $directory): array
    {
        // Read the details before anything can drop them
        $blocks = EmbeddedMetadataBlocks::fromStream(Utils::tryFopen($original, 'rb'));
        $details = $this->detailsReader->read($blocks);
        $xmp = $this->keptDetails->packet(
            $blocks->xmp,
            array_values(array_filter(Arr::wrap($details['creators'] ?? []), \is_string(...))),
            \is_string($details['copyright_notice'] ?? null) ? $details['copyright_notice'] : null
        );
        $orientation = $this->orientation($blocks->exif);

        $quality = Config::integer('image_reduction.quality');
        $working = "{$directory}/working";
        $changes = [];

        // Handles are strings on both sides, so a loose comparison gives the same answer
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: TrueToFalse
        $isLimited = \in_array($asset->containerHandle(), Config::array('image_reduction.containers'), true);

        try {
            // Make every change to the picture in one save
            $changes = $this->normalizer->normalize(
                $original,
                $working,
                $quality,
                $isLimited
                    ? [Config::integer('image_reduction.width'), Config::integer('image_reduction.height')]
                    : null,
                $orientation
            );
        } catch (Throwable $throwable) {
            // Go on without it, since the details still have to be removed
            Log::warning('An image could not be converted, turned or reduced, so its picture was kept as uploaded.', [
                'asset' => $asset->id(),
                'error' => $throwable->getMessage(),
            ]);
        }

        // Start from the original when the picture needs no change, or could not be changed
        if ($changes === []) {
            File::copy($original, $working);
        }

        // An asset's ID is always a string, so the empty one only narrows the type
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $stopped = $this->optimizer->optimize($working, $quality, \is_string($asset->id()) ? $asset->id() : '');

        // Write the kept details back, with the orientation where the picture was not turned
        $clean = "{$directory}/clean";

        // The changes are all strings, so a loose comparison gives the same answer
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: TrueToFalse
        $orientation = \in_array('turned', $changes, true) ? 1 : $orientation;

        // Report another format under an image's name, whose details would stay without a word
        if (! $this->cleaner->clean($working, $clean, $xmp, $orientation)) {
            throw new RuntimeException('The file is not in a format its extension stands for.');
        }

        // Use the result when the picture had to change, whatever its size
        if (array_intersect(['converted', 'turned'], $changes) !== []) {
            return [$clean, [...$changes, 'cleaned'], $stopped];
        }

        // Otherwise see what cleaning alone gives, which changes no pixels
        $cleanOriginal = "{$directory}/clean-original";

        try {
            $this->cleaner->clean($original, $cleanOriginal, $xmp, $orientation);
        } catch (RuntimeException) {
            // A program can mend a damaged file, whose original then cannot be cleaned
            return [$clean, [...$changes, 'optimized', 'cleaned'], $stopped];
        }

        $isCleaned = md5_file($cleanOriginal) !== md5_file($original);

        // Use whichever is smaller
        if (filesize($clean) < filesize($cleanOriginal)) {
            return [$clean, [...$changes, 'optimized', ...($isCleaned ? ['cleaned'] : [])], $stopped];
        }

        return [$cleanOriginal, $isCleaned ? ['cleaned'] : [], $stopped];
    }

    /**
     * Read the orientation from an EXIF block.
     *
     * @param  string|null  $exif  The block, from its TIFF header on.
     * @return int<1, 8> From 1 to 8, where 1 is upright and stands for a missing or unknown value.
     */
    private function orientation(?string $exif): int
    {
        // An image without the block is shown as it is stored
        if ($exif === null) {
            return 1;
        }

        // The first two bytes say which end of a number comes first
        $isLittle = str_starts_with($exif, 'II');
        $number = function (int $at, int $size) use ($exif, $isLittle): int {
            $bytes = substr($exif, $at, $size);

            // At most four bytes are read, which always give an integer. The cast only narrows the type
            // owner: @joshdaugherty, review: 2027-01-28
            // @pest-mutate-ignore: RemoveIntegerCast
            return (int) hexdec(bin2hex($isLittle ? strrev($bytes) : $bytes));
        };

        // Look through the first list of values, where the setting is
        $start = $number(4, 4);

        for ($entry = 0; $entry < $number($start, 2); $entry++) {
            $at = $start + 2 + 12 * $entry;

            if ($number($at, 2) === 0x0112) {
                $orientation = $number($at + 8, 2);

                return $orientation <= 8 ? max(1, $orientation) : 1;
            }
        }

        return 1;
    }

    /**
     * Make an empty directory for the working copies.
     *
     * @return string Absolute path of the directory.
     */
    private function makeTemporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().'/image-processing-'.bin2hex(random_bytes(8));

        // Stop here when the copies have nowhere to go
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('A temporary directory could not be created.');
        }

        return $directory;
    }

    /**
     * Copy an asset's stored file to a local path.
     *
     * @param  Asset  $asset  The asset.
     * @param  string  $target  Absolute path to copy the file to.
     */
    private function copyFromDisk(Asset $asset, string $target): void
    {
        $stream = $asset->stream();

        // Report a stored file that cannot be opened
        if (! \is_resource($stream)) {
            throw new RuntimeException('The stored file could not be read.');
        }

        // Copy in pieces, since the file can be tens of megabytes
        $copied = file_put_contents($target, $stream);
        fclose($stream);

        // Report a copy that failed or stopped short
        if ($copied !== $asset->disk()->size($asset->path())) {
            throw new RuntimeException('The stored file could not be copied.');
        }
    }

    /**
     * Overwrite an asset's stored file and record the new file's size and dimensions.
     *
     * @param  Asset  $asset  The asset.
     * @param  string  $source  Absolute path of the file to store.
     */
    private function replaceFile(Asset $asset, string $source): void
    {
        // Load the asset's own fields first, so they are written back with the new details. The
        // database driver has already loaded them on every asset it saves or finds
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: RemoveMethodCall
        $asset->hydrate();

        $stream = fopen($source, 'rb');

        // Report a copy that cannot be opened. Laravel turns the warning from `fopen()` into an
        // exception first, so this only narrows the type
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: FalseToTrue
        if ($stream === false) {
            throw new RuntimeException('The working copy could not be read.');
        }

        try {
            // Overwrite the stored file under the same name
            $stored = $asset->disk()->put($asset->path(), $stream);
        } finally {
            // Close the working copy, which Windows cannot delete while it is open. The disk may
            // have closed it already
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }

        // Report a failed write, which the disk returns instead of throwing
        if ($stored === false) {
            throw new RuntimeException('The file could not be stored.');
        }

        // Replace the details held on the asset too, or its next save writes the old ones back
        $meta = $asset->generateMeta();
        $asset->hydrateMeta($meta);
        $asset->writeMeta($meta);
    }
}
