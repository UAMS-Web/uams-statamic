<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Assets\AssetUploadMetadataMapper;
use App\Services\Assets\AssetUploadTitleResolver;
use App\Services\Assets\PdfDocumentMetadataReader;
use Statamic\Assets\Asset;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetUploaded;

/**
 * Sets asset `title` and container-specific meta after upload from embedded metadata
 * or deslugified filename.
 *
 * Replacing the file of an existing asset fills only the fields that are blank, so
 * what an editor wrote stays (UAMS-Web/uams-statamic#2548).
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
     */
    public function __construct(
        private readonly AssetUploadTitleResolver $titleResolver,
        private readonly PdfDocumentMetadataReader $pdfDocumentMetadataReader,
        private readonly AssetUploadMetadataMapper $metadataMapper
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

        // Resolve supplemental meta (excerpt, alt, caption, exempt_from_alt) by container
        $updates = $this->metadataMapper->resolveMetaUpdates(
            $asset,
            $preloadedPdfDetails
        );

        // Resolve the title from the file or its name
        $title = $this->resolveTitle(
            $event,
            $asset,
            $preloadedPdfDetails
        );

        // Add the title when there is one
        if ($title !== '') {
            $updates['title'] = $title;
        }

        // Replacing a file keeps the details that are already set
        if (
            $event instanceof AssetReuploaded
            && $asset->container()->handle() !== self::GENERATED_FILES_CONTAINER
        ) {
            $updates = array_filter(
                $updates,
                fn (string $fieldHandle): bool => \in_array($asset->get($fieldHandle), [null, ''], true),
                ARRAY_FILTER_USE_KEY
            );
        }

        // Skip persisting when nothing changed
        if ($updates === []) {
            return;
        }

        // Write each value onto the asset data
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
     * Resolve the title: the one embedded in the file, else one made from its name.
     *
     * @param  AssetUploaded|AssetReuploaded  $event  Statamic event carrying the original client filename when available.
     * @param  Asset  $asset  Asset whose file is read.
     * @param  array<string, mixed>|null  $preloadedPdfDetails  Merged PDF details, or null when the file is not a PDF.
     * @return string Title text for blueprint `title` (empty when there is none).
     */
    private function resolveTitle(
        AssetUploaded|AssetReuploaded $event,
        Asset $asset,
        ?array $preloadedPdfDetails
    ): string {
        // Prefer embedded title from getID3-backed metadata or preloaded PDF details
        $embeddedTitle = $this->titleResolver->resolveEmbeddedTitle(
            $asset,
            $preloadedPdfDetails
        ) ?? '';

        // Fall back to a title made from the filename
        return $embeddedTitle !== ''
            ? $embeddedTitle
            : $this->resolveFilenameTitle(
                $event,
                $asset
            );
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
