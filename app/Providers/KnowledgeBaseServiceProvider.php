<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\ComputedFields\Registration\SitemapInclusionComputedsRegistrar;
use App\Services\OrphanedAncestors\OrphanedAncestorResolver;
use App\Support\Collections\CollectionExtensions;
use Illuminate\Support\ServiceProvider;
use Statamic\Entries\Entry;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: RemoveMethodCall, RemoveNullSafeOperator
/**
 * Registers the site's half of the `knowledge_bases` collection, which `uams-web/aether-knowledge-base` serves (#1619).
 *
 * The add-on ships the blueprints, views, entry class, listeners, scopes, tags, computeds and
 * engagement routes, and registers its entry class on `aether-shared`'s `EntryClassRegistry`
 * itself (#1653). The sitemap inclusion rule stays with the site because it reads the site's
 * orphaned-ancestor resolver (UAMS-Web/uams-statamic-archive#1455).
 */
class KnowledgeBaseServiceProvider extends ServiceProvider
{
    /**
     * The collection the add-on serves.
     */
    public const string COLLECTION = 'knowledge_bases';

    /**
     * Register the sitemap inclusion rule for `knowledge_bases`.
     */
    #[\Override]
    public function register(): void
    {
        // Keep an entry redirected away by an unpublished ancestor, or opted out by an editor, out of the sitemap
        $this->app->make(CollectionExtensions::class)->sitemapInclusionRule(
            self::COLLECTION,
            fn (Entry $entry, mixed $_stored): bool => SitemapInclusionComputedsRegistrar::shouldIncludeKnowledgeBaseEntry(
                $this->app->make(OrphanedAncestorResolver::class)->resolve($entry)?->redirectUrl,
                $entry->value(SitemapInclusionComputedsRegistrar::EDITOR_TOGGLE_HANDLE),
            ),
        );
    }
}
