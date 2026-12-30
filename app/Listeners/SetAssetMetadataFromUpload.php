<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Assets\AssetUploadMetadataMapper;
use App\Services\Assets\AssetUploadTitleResolver;
use App\Services\Assets\EmbeddedImageDetailsCopier;
use App\Services\Assets\PdfDocumentMetadataReader;
use Illuminate\Support\Facades\Log;
use Statamic\Assets\Asset;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetUploaded;
use Throwable;

/**
 * Sets asset `title` and container-specific meta after upload from embedded metadata
 * or deslugified filename.
 *
 * In the image containers, and when the file of an existing asset is replaced, only empty
 * fields are filled, so what an editor or an import has set stays.
 */
class SetAssetMetadataFromUpload
{
    /**
     * Container whose files are generated, so its details always follow the file.
     *
     * `aether-posts` replaces a news release's PDF each time the release changes, and
     * the asset's title and excerpt reach it through that PDF.
     */
    private const string GENERATED_FILES_CONTAINER = 'news_releases';

    /**
     * Create the listener with upload metadata services.
     *
     * @param  AssetUploadTitleResolver  $titleResolver  Resolves embedded or filename-derived asset titles.
     * @param  PdfDocumentMetadataReader  $pdfDocumentMetadataReader  Loads merged PDF details once per upload.
     * @param  AssetUploadMetadataMapper  $metadataMapper  Maps embedded fields to blueprint handles by container.
     * @param  EmbeddedImageDetailsCopier  $detailsCopier  Fills an image's empty fields from its embedded details.
     */
    public function __construct(
        private readonly AssetUploadTitleResolver $titleResolver,
        private readonly PdfDocumentMetadataReader $pdfDocumentMetadataReader,
        private readonly AssetUploadMetadataMapper $metadataMapper,
        private readonly EmbeddedImageDetailsCopier $detailsCopier
    ) {}

    /**
     * Apply title and mapped meta from file metadata or original filename after upload.
     *
     * @param  AssetUploaded|AssetReuploaded  $event  Statamic event after an asset file is uploaded or replaced.
     */
    public function handle(
        AssetUploaded|AssetReuploaded $event
    ): void {
        // Resolve the Statamic asset from the event
        /** @var Asset $asset */
        $asset = $event->asset;

        // Parse PDF details once when the upload is a PDF (title + excerpt mapping)
        $extension = strtolower((string) $asset->extension());

        // Load merged PDF metadata when the file is a PDF
        $preloadedPdfDetails = $extension === 'pdf'
            ? $this->pdfDocumentMetadataReader->loadDetails($asset)
            : null;

        // Fill an image's empty fields from its embedded details
        $isImage = $this->detailsCopier->covers($asset);
        $updates = $isImage ? $this->embeddedDetails($asset) : [];

        // Keep what is set in an image, and in any asset whose file is replaced
        $fillsOnlyBlanks = $isImage || (
            $event instanceof AssetReuploaded
            && $asset->container()->handle() !== self::GENERATED_FILES_CONTAINER
        );

        // Resolve the title from other sources, unless there is one to keep
        if (
            ! isset($updates['title'])
            && (! $fillsOnlyBlanks || EmbeddedImageDetailsCopier::isBlank($asset->get('title')))
        ) {
            // Prefer an embedded title from getID3-backed metadata or preloaded PDF details
            $title = $this->titleResolver->resolveEmbeddedTitle(
                $asset,
                $preloadedPdfDetails
            ) ?? '';

            // Fall back to the original filename
            if ($title === '') {
                $title = $this->resolveFilenameTitle(
                    $event,
                    $asset
                );
            }

            // Leave the title alone when neither gives one
            if ($title !== '') {
                $updates['title'] = $title;
            }
        }

        // Resolve supplemental meta (excerpt, caption) by container
        $metaUpdates = $this->metadataMapper->resolveMetaUpdates(
            $asset,
            $preloadedPdfDetails
        );

        // Add each mapped field, but where values are kept only if nothing is set
        foreach ($metaUpdates as $fieldHandle => $value) {
            if (
                ! $fillsOnlyBlanks
                || (! isset($updates[$fieldHandle]) && EmbeddedImageDetailsCopier::isBlank($asset->get($fieldHandle)))
            ) {
                $updates[$fieldHandle] = $value;
            }
        }

        // Make text that came from the file safe to print
        if ($isImage) {
            $updates = array_map(EmbeddedImageDetailsCopier::safeText(...), $updates);
        }

        // Skip persisting when nothing changed
        if ($updates === []) {
            return;
        }

        // Apply each value to the asset data
        foreach ($updates as $fieldHandle => $value) {
            $asset->set(
                $fieldHandle,
                $value
            );
        }

        // Persist meta so the control panel and indexes see updates
        $asset->save();
    }

    /**
     * Get the values an image's embedded details give its empty fields.
     *
     * The upload goes on without them when they cannot be read.
     *
     * @param  Asset  $asset  The uploaded image.
     * @return array<string, mixed>
     */
    private function embeddedDetails(Asset $asset): array
    {
        try {
            return $this->detailsCopier->updatesFor($asset);
        } catch (Throwable $throwable) {
            // Name the asset, so its details can be filled in by hand
            Log::warning('The details embedded in an image could not be copied.', [
                'asset' => $asset->id(),
                'error' => $throwable->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Resolve display title from the upload's original name or stored stem.
     *
     * @param  AssetUploaded|AssetReuploaded  $event  Statamic event carrying the original client filename when available.
     * @param  AssetContract  $asset  Asset whose title stem may be derived from disk path.
     * @return string Title text for blueprint `title` (empty when no stem is available).
     */
    private function resolveFilenameTitle(
        AssetUploaded|AssetReuploaded $event,
        AssetContract $asset
    ): string {
        // Read original filename from the event when present
        $original = $event->originalFilename ?? '';

        // Check if the event carries a usable original filename
        if (
            \is_string($original)
            && $original !== ''
        ) {
            // Build title from client original name (preserves casing)
            return $this->titleResolver->titleFromOriginalFilename($original);
        }

        // Fall back to deslugifying the stored filename stem
        return $this->titleResolver->titleFromAssetFilenameStem($asset->filename());
    }
}
