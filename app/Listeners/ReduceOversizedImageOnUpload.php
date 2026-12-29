<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Assets\OversizedImageReducer;
use App\Statamic\Eloquent\Assets\Asset;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetUploaded;
use Throwable;

/**
 * Reduces an oversized image after it is uploaded, replaced or imported.
 *
 * Register it after `SetAssetMetadataFromUpload`, which reads the file as it was uploaded.
 * An upload never fails because of this step: the original file is kept, with a logged
 * warning, whenever the image cannot be reduced.
 */
class ReduceOversizedImageOnUpload
{
    /**
     * The file extensions an image is read for.
     *
     * @var list<string>
     */
    private const array EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * Create the listener with the service that reduces a file.
     *
     * @param  OversizedImageReducer  $reducer  Writes the reduced copy.
     */
    public function __construct(
        private readonly OversizedImageReducer $reducer
    ) {}

    /**
     * Replace the stored file with a reduced copy, when it is larger than it needs to be.
     *
     * @param  AssetUploaded|AssetReuploaded  $event  Statamic event after an asset file is uploaded or replaced.
     */
    public function handle(
        AssetUploaded|AssetReuploaded $event
    ): void {
        /** @var Asset $asset */
        $asset = $event->asset;

        // Handles are strings on both sides, so a loose comparison gives the same answer
        // @pest-mutate-ignore: TrueToFalse
        $isListed = \in_array($asset->containerHandle(), Config::array('image_reduction.containers'), true);

        // Leave other containers and file types alone
        if (! $isListed || ! $asset->extensionIsOneOf(self::EXTENSIONS)) {
            return;
        }

        $directory = null;

        try {
            // Work on copies in a private directory, so the stored file stays whole until the end
            $directory = $this->makeTemporaryDirectory();
            $original = "{$directory}/original";
            $reduced = "{$directory}/reduced";
            $this->copyFromDisk($asset, $original);

            // Keep the upload when it does not need reducing
            if (! $this->reducer->reduce(
                $original,
                $reduced,
                Config::integer('image_reduction.width'),
                Config::integer('image_reduction.height'),
                Config::integer('image_reduction.quality')
            )) {
                return;
            }

            // Store the reduced copy, and put the original back if that does not finish
            try {
                $this->replaceFile($asset, $reduced);
            } catch (Throwable $throwable) {
                $this->replaceFile($asset, $original);

                throw $throwable;
            }
        } catch (Throwable $throwable) {
            // Name the asset, so the image can be found and replaced by hand
            Log::warning('An uploaded image could not be reduced, so it was kept as uploaded.', [
                'asset' => $asset->id(),
                'error' => $throwable->getMessage(),
            ]);
        } finally {
            // Remove the copies
            if ($directory !== null) {
                File::deleteDirectory($directory);
            }
        }
    }

    /**
     * Make an empty directory for the working copies.
     *
     * @return string Absolute path of the directory.
     */
    private function makeTemporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().'/image-reduction-'.bin2hex(random_bytes(8));

        // Stop here when the copies have nowhere to go
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('A temporary directory could not be created.');
        }

        return $directory;
    }

    /**
     * Copy an asset's stored file to a local path.
     *
     * @param  Asset  $asset  The uploaded asset.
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
     * @param  Asset  $asset  The uploaded asset.
     * @param  string  $source  Absolute path of the file to store.
     */
    private function replaceFile(Asset $asset, string $source): void
    {
        // Load the asset's own fields first, so they are written back with the new details. The
        // database driver has already loaded them on every asset it saves or finds
        // @pest-mutate-ignore: RemoveMethodCall
        $asset->hydrate();

        $stream = fopen($source, 'rb');

        // Report a copy that cannot be opened. Laravel turns the warning from `fopen()` into an
        // exception first, so this only narrows the type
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
