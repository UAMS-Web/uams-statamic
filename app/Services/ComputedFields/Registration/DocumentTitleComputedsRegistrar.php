<?php

declare(strict_types=1);

namespace App\Services\ComputedFields\Registration;

use App\Services\Seo\DocumentTitle;
use App\Support\Collections\CollectionExtensions;
use UAMSWeb\Aether\Seo\Titles\DocumentTitles;

/**
 * Registers the `document_title` formulas for the templated `people` (provider
 * profiles) and `clinical_locations` collections (UAMS-Web/uams-statamic-archive#1329/UAMS-Web/uams-statamic-archive#1330)
 * on the `uams-web/aether-seo` title registry, which adds each one as a computed field. The
 * `people` title is registered through {@see CollectionExtensions} (UAMS-Web/uams-statamic-archive#3180).
 *
 * The add-on's `title` partial reads `document_title`, then the stored title, then the
 * site name, so only these two collections emit a composed title (UAMS-Web/uams-statamic#2323).
 */
final readonly class DocumentTitleComputedsRegistrar
{
    /**
     * @param  DocumentTitle  $documentTitle  Composes and disambiguates the location `<title>`.
     * @param  CollectionExtensions  $extensions  Supplies the titles packages register, including the `people` one.
     * @param  DocumentTitles  $titles  The add-on's registry the formulas are added to.
     */
    public function __construct(
        private DocumentTitle $documentTitle,
        private CollectionExtensions $extensions,
        private DocumentTitles $titles,
    ) {
        //
    }

    /**
     * Register the `document_title` formula for each templated collection.
     */
    public function register(): void
    {
        // Collections that bring their own title. Provider profiles:
        // Name | Primary Specialty | City, ST | UAMS Health.
        foreach ($this->extensions->documentTitles() as $collection => $documentTitle) {
            $this->titles->register($collection, $documentTitle);
        }

        // Locations: Location Name | City, ST | UAMS Health.
        $this->titles->register('clinical_locations', $this->documentTitle->forClinicalLocation(...));
    }
}
