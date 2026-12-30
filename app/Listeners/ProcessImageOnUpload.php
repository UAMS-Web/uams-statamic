<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Assets\StoredImageProcessor;
use App\Statamic\Eloquent\Assets\Asset;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetUploaded;

/**
 * Prepares an uploaded or replaced image for the public site.
 *
 * It runs after `SetAssetMetadataFromUpload`, which copies the embedded details to the asset.
 * The processor makes sure of that copy before it removes them from the file.
 */
class ProcessImageOnUpload
{
    /**
     * Create the listener.
     *
     * @param  StoredImageProcessor  $processor  Runs the steps on the stored image.
     */
    public function __construct(
        private readonly StoredImageProcessor $processor
    ) {}

    /**
     * Process the stored image, unless it is another kind of file or in another container.
     *
     * @param  AssetUploaded|AssetReuploaded  $event  Statamic event after an asset file is uploaded or replaced.
     */
    public function handle(
        AssetUploaded|AssetReuploaded $event
    ): void {
        /** @var Asset $asset */
        $asset = $event->asset;

        // An upload never fails because of this step
        if ($this->processor->handles($asset)) {
            $this->processor->process($asset);
        }
    }
}
