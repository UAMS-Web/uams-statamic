<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Rules\PortraitAnswer;
use Statamic\Assets\Asset;
use Statamic\Events\AssetUploaded;

/**
 * Mark an uploaded portrait as one whose questions have to be answered (UAMS-Web/uams-statamic#2745).
 *
 * An imported portrait is uploaded too. Its old address, which the importer stores afterward, is
 * what exempts it.
 */
class MarkNewPortrait
{
    /**
     * The containers that ask the portrait questions.
     */
    private const array CONTAINERS = ['portraits', 'portraits_wide'];

    /**
     * Handle the upload.
     *
     * @param  AssetUploaded  $event  The uploaded asset.
     */
    public function handle(AssetUploaded $event): void
    {
        $asset = $event->asset;

        if ($asset instanceof Asset && \in_array($asset->containerHandle(), self::CONTAINERS, true)) {
            $asset->set(PortraitAnswer::NEW_UPLOAD, true);
            $asset->save();
        }
    }
}
