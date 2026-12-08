<?php

declare(strict_types=1);

namespace App\Support\Collections;

use Closure;
use Illuminate\Container\Attributes\Singleton;
use Statamic\Entries\Entry;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: AlwaysReturnEmptyArray, IfNegated, RemoveNot
/**
 * The registration point through which a package adds collection behavior to site core (UAMS-Web/uams-statamic-archive#3180).
 *
 * Site core reads three kinds of per-collection behavior from here instead of naming the collections
 * that supply them: a sitemap inclusion rule, a document title, and taking part in scheduled
 * publishing. The `people` collection registers all three through
 * {@see App\Providers\PeopleCollectionServiceProvider}. The entry class a collection's rows are
 * built as is registered on `aether-shared`'s `EntryClassRegistry` instead (#1653).
 *
 * Registration happens while providers register, before any provider boots, so every consumer reads
 * a complete set: the computed field registrars in `ComputedPropertiesProvider::boot()` and the
 * scheduled publishing job.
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
     * @var list<string>
     */
    private array $scheduledPublishingCollections = [];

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

    /**
     * Include the collection in scheduled publishing. It must be undated, with `publish_at` and
     * `unpublish_at` on its blueprints.
     */
    public function scheduledPublishing(string $collection): void
    {
        // Every element and the needle are strings, so a loose match is the same.
        // @pest-mutate-ignore: TrueToFalse
        if (! \in_array($collection, $this->scheduledPublishingCollections, true)) {
            $this->scheduledPublishingCollections[] = $collection;
        }
    }

    /**
     * @return list<string>
     */
    public function scheduledPublishingCollections(): array
    {
        return $this->scheduledPublishingCollections;
    }
}
