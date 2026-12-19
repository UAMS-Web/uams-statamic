<?php

declare(strict_types=1);

namespace App\Support\Collections;

use Closure;
use Illuminate\Container\Attributes\Singleton;
use Statamic\Entries\Entry;

/**
 * The registration point through which a package adds collection behavior to site core (UAMS-Web/uams-statamic-archive#3180).
 *
 * Site core reads two kinds of per-collection behavior from here instead of naming the collections
 * that supply them: a sitemap inclusion rule and a document title. The `people` collection registers
 * both through {@see App\Providers\PeopleCollectionServiceProvider}. The entry class a collection's
 * rows are built as is registered on `aether-shared`'s `EntryClassRegistry` instead (#1653), and
 * taking part in scheduled publishing on `aether-publishing`'s `ScheduledPublishingCollections` (#2003).
 *
 * Registration happens while providers register, before any provider boots, so every consumer reads
 * a complete set: the computed field registrars in `ComputedPropertiesProvider::boot()`.
 */
#[Singleton]
final class CollectionExtensions
{
    /**
     * @var array<string, Closure(Entry, mixed): bool>
     */
    private array $sitemapInclusionRules = [];

    /**
     * @var array<string, Closure(Entry): string>
     */
    private array $documentTitles = [];

    /**
     * Decide whether the collection's entries appear in the XML sitemap.
     *
     * @param  Closure(Entry, mixed): bool  $rule  Receives the entry and the stored value, as a computed field does.
     */
    public function sitemapInclusionRule(string $collection, Closure $rule): void
    {
        $this->sitemapInclusionRules[$collection] = $rule;
    }

    /**
     * @return array<string, Closure(Entry, mixed): bool>
     */
    public function sitemapInclusionRules(): array
    {
        return $this->sitemapInclusionRules;
    }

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
