<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\ComputedFields\Registration\SitemapInclusionComputedsRegistrar;
use App\Services\OrphanedAncestors\OrphanedAncestorResolver;
use App\Support\Collections\CollectionExtensions;
use Illuminate\Support\ServiceProvider;
use Statamic\Entries\Entry;
use UAMSWebAetherKnowledgeBase\Entries\KnowledgeBaseEntry;

/**
 * Registers the site's half of the `knowledge_bases` collection, which `uams-web/aether-knowledge-base` serves (#1619).
 *
 * The add-on ships the blueprints, views, entry class, listeners, scopes, tags, computeds and
 * engagement routes. Two things stay with the site because they rest on site code: building
 * `knowledge_bases` rows as the add-on's entry class, through the site's collection extensions
 * and entries store (UAMS-Web/uams-statamic-archive#826, the live `mount_prefix` route token),
 * and the sitemap inclusion rule, which reads the site's orphaned-ancestor resolver
 * (UAMS-Web/uams-statamic-archive#1455).
 *
 * Listed ahead of `CustomEntryServiceProvider`, whose `register()` reads the registered entry
 * classes into `cache.serializable_classes`.
 */
class KnowledgeBaseServiceProvider extends ServiceProvider
{
    /**
     * The collection the add-on serves.
     */
    public const string COLLECTION = 'knowledge_bases';

    /**
     * Register the entry class and the sitemap inclusion rule for `knowledge_bases`.
     */
    #[\Override]
    public function register(): void
    {
        // Read the extension point
        $extensions = $this->app->make(CollectionExtensions::class);

        // Build `knowledge_bases` rows as the add-on's entry class
        $extensions->entryClass(self::COLLECTION, KnowledgeBaseEntry::class);

        // Keep an entry redirected away by an unpublished ancestor, or opted out by an editor, out of the sitemap
        $extensions->sitemapInclusionRule(
            self::COLLECTION,
            fn (Entry $entry, mixed $_stored): bool => SitemapInclusionComputedsRegistrar::shouldIncludeKnowledgeBaseEntry(
                $this->app->make(OrphanedAncestorResolver::class)->resolve($entry)?->redirectUrl,
                $entry->value(SitemapInclusionComputedsRegistrar::EDITOR_TOGGLE_HANDLE),
            ),
        );
    }
}
