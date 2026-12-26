<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\OrphanedAncestors\OrphanedAncestorResolver;
use Illuminate\Support\ServiceProvider;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\Seo\Sitemaps\SitemapInclusion;
use UAMSWeb\Aether\Seo\Sitemaps\SitemapInclusionRules;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: RemoveMethodCall
/**
 * Registers the site's half of the `knowledge_bases` collection, which `uams-web/aether-knowledge-base` serves (#1619).
 *
 * The add-on ships the blueprints, views, entry class, listeners, scopes, tags, computeds and
 * engagement routes, and registers its entry class on `aether-shared`'s `EntryClassRegistry`
 * itself (#1653). The sitemap inclusion rule stays with the site because it reads the site's
 * orphaned-ancestor resolver (UAMS-Web/uams-statamic-archive#1455), and is registered on `uams-web/aether-seo`'s
 * rule registry (UAMS-Web/uams-statamic#2324).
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
        $this->app->make(SitemapInclusionRules::class)->register(
            self::COLLECTION,
            fn (Entry $entry, mixed $_stored): bool => $this->app->make(OrphanedAncestorResolver::class)->resolve($entry) === null
                && $entry->value(SitemapInclusion::EDITOR_TOGGLE_HANDLE) !== false,
        );
    }
}
