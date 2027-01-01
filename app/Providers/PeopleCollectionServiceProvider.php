<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\People\BlueprintPublishingReadiness;
use App\Services\PubMed\PubMedEsummaryService;
use App\Services\Seo\DocumentTitle;
use App\Support\Collections\CollectionExtensions;
use App\Support\References\EntryReferenceRepointer;
use Illuminate\Support\ServiceProvider;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\People\Contracts\EntryReferenceRepointer as EntryReferenceRepointerContract;
use UAMSWeb\Aether\People\Contracts\MergeRedirectWriter;
use UAMSWeb\Aether\People\Contracts\PublicationCitations;
use UAMSWeb\Aether\People\Contracts\PublishingReadiness;
use UAMSWeb\Aether\People\Entries\PersonEntry;
use UAMSWeb\Aether\People\Merge\RedirectsGlobalWriter;
use UAMSWeb\Aether\People\Support\PeopleCollection;
use UAMSWeb\Aether\People\Support\PersonVisibility;
use UAMSWeb\Aether\Publishing\ScheduledPublishingCollections;
use UAMSWeb\Aether\Seo\Sitemaps\SitemapInclusion;
use UAMSWeb\Aether\Seo\Sitemaps\SitemapInclusionRules;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: CoalesceEqualToEqual, ForeachEmptyIterable, RemoveArrayItem, RemoveMethodCall
/**
 * The site's side of `uams-web/aether-people` (#696).
 *
 * The add-on carries the `people` collection and its provider layer, and declares a
 * contract for each thing it reads from the site. This provider binds those contracts,
 * and registers the `people` behavior that lives in site core through
 * {@see CollectionExtensions} (UAMS-Web/uams-statamic-archive#3180) and its scheduled publishing on
 * `aether-publishing`'s {@see ScheduledPublishingCollections} (#2003).
 *
 * Contracts bound:
 *
 * - **`EntryReferenceRepointer`:** the site's {@see EntryReferenceRepointer}, which
 *   re-points a merged person's references in entries, global sets and taxonomy terms
 *   (UAMS-Web/aether-people#97).
 * - **`MergeRedirectWriter`:** the add-on's {@see RedirectsGlobalWriter}, which appends the
 *   merge's redirects to each site's localization of the `redirects` global, as the site
 *   did before the move (UAMS-Web/aether-people#101).
 * - **`PublicationCitations`:** {@see PubMedEsummaryService}, which reads the PubMed
 *   E-summary cache the site warms.
 * - **`PublishingReadiness`:** {@see BlueprintPublishingReadiness}, which checks a person against
 *   the blueprint with `aether-incomplete-entries`' validator (#2489).
 *
 * The add-on binds its two organization contracts, `DepartmentHubRoster` and
 * `OrganizationDisplayName`, to its own classes, since it carries `organizations`
 * (UAMS-Web/aether-people#183).
 *
 * `aether-posts` reads a site's department and its leadership through `aether-shared`'s
 * `DepartmentHubOrganizationLookup` and `DepartmentHubPeopleLookup`, which `aether-people` binds
 * from v0.11.0 (#1612).
 *
 * The add-on registers {@see PersonEntry} as the `people` entry class on `aether-shared`'s
 * `EntryClassRegistry` itself (#1767), so this provider registers none.
 *
 * Collection behavior:
 *
 * - **Sitemap inclusion:** `uams-web/aether-seo`'s status gate, plus exclusion of a person with no profile page (UAMS-Web/uams-statamic-archive#43), registered on the add-on's rule registry (UAMS-Web/uams-statamic#2324).
 * - **Document title:** Name | Primary Specialty | City, ST | UAMS Health (UAMS-Web/uams-statamic-archive#1329).
 * - **Scheduled publishing:** `people` is undated and its blueprints carry `publish_at` and `unpublish_at`.
 */
final class PeopleCollectionServiceProvider extends ServiceProvider
{
    /**
     * The add-on's contracts and the site classes bound to them.
     *
     * @var array<class-string, class-string> Contract => site or add-on implementation.
     */
    public const array CONTRACT_BINDINGS = [
        EntryReferenceRepointerContract::class => EntryReferenceRepointer::class,
        MergeRedirectWriter::class => RedirectsGlobalWriter::class,
        PublicationCitations::class => PubMedEsummaryService::class,
        PublishingReadiness::class => BlueprintPublishingReadiness::class,
    ];

    /**
     * Bind the add-on's contracts and register the people behavior while providers
     * register, so every consumer that runs at boot reads them.
     */
    #[\Override]
    public function register(): void
    {
        // Bind each contract the add-on declares to its implementation
        foreach (self::CONTRACT_BINDINGS as $contract => $implementation) {
            $this->app->bind($contract, $implementation);
        }

        // Read the extension point and the collection handle
        $extensions = $this->app->make(CollectionExtensions::class);
        $people = PeopleCollection::handle();

        // Exclude a person with no profile page from the sitemap
        $this->app->make(SitemapInclusionRules::class)->register(
            $people,
            // The level is read from the entry's own data, as PersonEntry::route()
            // reads it, so the sitemap mirrors actual URI resolution rather than
            // diverging via origin inheritance.
            static fn (Entry $entry, mixed $_stored): bool => PersonVisibility::for($entry)->isMachineReadable()
                && SitemapInclusion::statusGate($entry),
        );

        // Resolved on first use rather than here, because its dependencies are not all registered yet
        $documentTitle = null;
        $extensions->documentTitle(
            $people,
            function (Entry $entry) use (&$documentTitle): string {
                $documentTitle ??= $this->app->make(DocumentTitle::class);

                return $documentTitle->forPeople($entry);
            },
        );

        // Hold back a scheduled `people` entry until its date
        $this->app->make(ScheduledPublishingCollections::class)->register($people);
    }
}
