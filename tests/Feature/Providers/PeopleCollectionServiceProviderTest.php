<?php

declare(strict_types=1);

use App\Providers\PeopleCollectionServiceProvider;
use App\Services\People\BlueprintPublishingReadiness;
use App\Services\PubMed\PubMedEsummaryService;
use App\Services\Seo\DocumentTitle;
use App\Support\Collections\CollectionExtensions;
use App\Support\References\EntryReferenceRepointer;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Tests\TestCase;
use UAMSWeb\Aether\People\Contracts\DepartmentHubRoster;
use UAMSWeb\Aether\People\Contracts\EntryReferenceRepointer as EntryReferenceRepointerContract;
use UAMSWeb\Aether\People\Contracts\MergeRedirectWriter;
use UAMSWeb\Aether\People\Contracts\OrganizationDisplayName;
use UAMSWeb\Aether\People\Contracts\PublicationCitations;
use UAMSWeb\Aether\People\Contracts\PublishingReadiness;
use UAMSWeb\Aether\People\Merge\RedirectsGlobalWriter;
use UAMSWeb\Aether\People\Organizations\DepartmentHubPeopleRoster;
use UAMSWeb\Aether\People\Organizations\OrganizationPublicLabelService;
use UAMSWeb\Aether\Seo\Sitemaps\SitemapInclusionRules;

uses(TestCase::class);

covers(PeopleCollectionServiceProvider::class);

/**
 * `PeopleCollectionServiceProvider` binds the contracts `uams-web/aether-people`
 * declares to the site's implementations, and registers the `people` sitemap rule
 * and document title through {@see CollectionExtensions} (UAMS-Web/uams-statamic#872); the sitemap rule
 * now goes to `aether-seo`'s `SitemapInclusionRules` (UAMS-Web/uams-statamic#2324).
 *
 * The scheduled publishing it also registers is pinned in `PublishingAddonWiringTest`. The
 * `people` entry class is the add-on's own registration (#1767), pinned in
 * `EntryClassRegistryBindingTest`.
 *
 * @command  php artisan test --compact tests/Feature/Providers/PeopleCollectionServiceProviderTest.php
 */

/**
 * The `people` rule the provider registered, failing the test when there is none.
 */
function peopleProviderRule(string $kind): Closure
{
    $rules = $kind === 'sitemap' ? app(SitemapInclusionRules::class)->all() : app(CollectionExtensions::class)->documentTitles();

    return $rules['people'] ?? throw new RuntimeException('No '.$kind.' rule is registered for people');
}

/**
 * A fresh document title service, built without the container's binding.
 */
function peopleProviderDocumentTitle(): DocumentTitle
{
    return app()->build(DocumentTitle::class);
}

/**
 * A `people` entry whose computed values come from `$values` and whose own
 * `visibility_level` is `$level`.
 *
 * @param  array<array-key, mixed>  $values
 */
function peopleProviderEntry(array $values, mixed $level): Entry
{
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('value')->andReturnUsing(static fn (string $key): mixed => $values[$key] ?? null);
    $entry->shouldReceive('get')->with('visibility_level')->andReturn($level);

    return $entry;
}

it('names each add-on contract and the class bound to it', function (): void {
    expect(PeopleCollectionServiceProvider::CONTRACT_BINDINGS)->toBe([
        EntryReferenceRepointerContract::class => EntryReferenceRepointer::class,
        MergeRedirectWriter::class => RedirectsGlobalWriter::class,
        PublicationCitations::class => PubMedEsummaryService::class,
        PublishingReadiness::class => BlueprintPublishingReadiness::class,
    ]);
});

it('binds each contract to its implementation, unshared', function (string $contract, string $implementation): void {
    $resolved = app($contract);

    expect(app()->bound($contract))->toBeTrue()
        ->and(app()->isShared($contract))->toBeFalse()
        ->and(\is_object($resolved) ? $resolved::class : null)->toBe($implementation);
})->with([
    'the reference repointer' => [EntryReferenceRepointerContract::class, EntryReferenceRepointer::class],
    'the merge redirect writer' => [MergeRedirectWriter::class, RedirectsGlobalWriter::class],
    'the publication citations' => [PublicationCitations::class, PubMedEsummaryService::class],
    'the publishing readiness' => [PublishingReadiness::class, BlueprintPublishingReadiness::class],
    // The add-on binds these two itself (UAMS-Web/aether-people#183)
    'the department hub roster' => [DepartmentHubRoster::class, DepartmentHubPeopleRoster::class],
    'the organization display name' => [OrganizationDisplayName::class, OrganizationPublicLabelService::class],
]);

it('keeps a person in the sitemap only when the shared gate and the profile page allow it', function (array $values, mixed $level, bool $expected): void {
    expect(peopleProviderRule('sitemap')(peopleProviderEntry($values, $level), null))->toBe($expected);
})->with([
    'a person with no stored level' => [[], null, true],
    'a person at Full' => [[], 'full', true],
    'a person at Listed' => [[], 'listed', false],
    'a person at References only' => [[], 'references', false],
    'a person at Withheld' => [[], 'withheld', false],
    'a private person' => [['editors_only' => true], null, false],
    'a password-protected person' => [['password_protected' => true], null, false],
    'a person the editor left out' => [['include_in_xml_sitemap' => false], null, false],
    // The level is read from the entry's own data, as PersonEntry::route() reads it
    'a level only in the computed value' => [['visibility_level' => 'listed'], null, true],
]);

it('titles a person through the document title service, built once on first use', function (): void {
    $builds = 0;
    app()->bind(DocumentTitle::class, function () use (&$builds): DocumentTitle {
        $builds++;

        return peopleProviderDocumentTitle();
    });

    $person = EntryFacade::make();
    if (! $person instanceof Entry) {
        throw new RuntimeException('Entry::make() did not make an entry');
    }

    $person->collection('people');
    $person->slug('jim-kirk');
    $person->data(['title' => 'James T. Kirk']);

    $title = peopleProviderRule('title');

    $expected = peopleProviderDocumentTitle()->forPeople($person);

    expect($expected)->toContain('James T. Kirk')
        ->and($builds)->toBe(0)
        ->and($title($person))->toBe($expected)
        ->and($title($person))->toBe($expected)
        ->and($builds)->toBe(1);
});
