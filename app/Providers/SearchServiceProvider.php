<?php

declare(strict_types=1);

namespace App\Providers;

use App\Search\Loupe\SiteFilteredLoupeIndex;
use App\Search\PrivateEntryVisibility;
use App\Search\SecurityHeadersResponseAllowance;
use App\Search\SubjectSiteTree;
use Daun\StatamicLoupe\Loupe\Index as LoupeIndex;
use Illuminate\Support\ServiceProvider;
use UAMSWeb\Aether\MultisiteIdentities\Support\SiteTreeCache;
use UAMSWeb\Aether\Search\Contracts\EntryVisibility;
use UAMSWeb\Aether\Search\Contracts\ResponseAllowance;
use UAMSWeb\Aether\Search\Contracts\SiteTree;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: RemoveMethodCall
/**
 * Binds this application's rules to the Aether Search seams.
 *
 * The Area of Expertise section searchable provider and suggestion presenter are registered
 * by `uams-web/aether-clinical` (UAMS-Web/uams-statamic#1612); the provider is wired into the
 * `default` (All results) index via the `clinical_expertise_section:*` searchables key in
 * `config/statamic/search.php`.
 *
 * The add-on binds its own default for each seam only when the application has not, and
 * it does so while booting, so these bindings belong in {@see register()}.
 */
final class SearchServiceProvider extends ServiceProvider
{
    /**
     * Bind this application's rules to the seams the add-on calls back into.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->bind(EntryVisibility::class, PrivateEntryVisibility::class);
        $this->app->bind(ResponseAllowance::class, SecurityHeadersResponseAllowance::class);
        // A parent site searches its subtree and its descendants are offered "All of <tier>" (#480)
        $this->app->bind(SiteTree::class, SubjectSiteTree::class);

        // The `loupe` driver makes its index through the container, so every `loupe` index
        // stores each document's site and hands Loupe the site filter (#646)
        $this->app->bind(LoupeIndex::class, SiteFilteredLoupeIndex::class);

        // One multisite tree per request, so search reads its cache at most once (#480)
        $this->app->scoped(SiteTreeCache::class);
    }
}
