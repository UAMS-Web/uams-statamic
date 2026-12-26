<?php

declare(strict_types=1);

namespace App\Support\Collections;

use Closure;
use Illuminate\Container\Attributes\Singleton;
use Statamic\Entries\Entry;

/**
 * The registration point through which a package adds collection behavior to site core (UAMS-Web/uams-statamic-archive#3180).
 *
 * Site core reads a per-collection document title from here instead of naming the collections that
 * supply one. The `people` collection registers its title through
 * {@see App\Providers\PeopleCollectionServiceProvider}. Sitemap inclusion rules are registered on
 * `aether-seo`'s `SitemapInclusionRules` instead (UAMS-Web/uams-statamic#2324). The entry class a collection's
 * rows are built as is registered on `aether-shared`'s `EntryClassRegistry` instead (#1653), and
 * taking part in scheduled publishing on `aether-publishing`'s `ScheduledPublishingCollections` (#2003).
 *
 * Registration happens while providers register, before any provider boots, so every consumer reads
 * a complete set: the document title registrar in `ComputedPropertiesProvider::boot()`.
 */
#[Singleton]
final class CollectionExtensions
{
    /**
     * @var array<string, Closure(Entry): string>
     */
    private array $documentTitles = [];

    /**
     * Compose the `document_title` of the collection's entries.
     *
     * @param  Closure(Entry): string  $title
     */
    public function documentTitle(string $collection, Closure $title): void
    {
        $this->documentTitles[$collection] = $title;
    }

    /**
     * @return array<string, Closure(Entry): string>
     */
    public function documentTitles(): array
    {
        return $this->documentTitles;
    }
}
