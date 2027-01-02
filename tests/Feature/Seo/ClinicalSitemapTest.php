<?php

declare(strict_types=1);

use MityDigital\Sitemapamic\Data\Source;
use MityDigital\Sitemapamic\Models\SitemapamicUrl;
use MityDigital\Sitemapamic\Support\Content\SourceResolver;
use MityDigital\Sitemapamic\Support\Content\UrlIterator;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\URL;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\Tree;
use Tests\Support\ContentSubmodule;
use Tests\Support\EntriesTermsAndTreesIsolatedTestCase;

// Entries, terms and trees isolated: each case saves entries, and a location joins its collection's tree.
uses(EntriesTermsAndTreesIsolatedTestCase::class);

/*
|--------------------------------------------------------------------------
| Clinical locations and clinical resources in the XML sitemap (#2523)
|--------------------------------------------------------------------------
|
| Both collections are public on the `health` site. The cases save entries and
| read the addresses Sitemapamic emits from the sources `config/sitemapamic.php`
| gives it, so a case fails when either handle is taken out. The rules that keep
| an entry out are registered by `uams-web/aether-clinical`.
|
| @command php artisan test --compact tests/Feature/Seo/ClinicalSitemapTest.php
*/

/**
 * Save a published entry, placed at the root of its collection's tree when it has one.
 *
 * @param  array<string, mixed>  $data  The entry's data besides its title.
 */
function clinicalSitemapEntry(string $collection, string $site, string $slug, array $data = [], ?string $blueprint = null): EntryInstance
{
    /** @var EntryInstance $entry */
    $entry = Entry::make();
    $entry->collection($collection);
    $entry->locale($site);

    if ($blueprint !== null) {
        $entry->blueprint($blueprint);
    }

    $entry->slug($slug);
    $entry->published(true);

    if (CollectionFacade::findByHandle($collection)?->dated() === true) {
        $entry->date('2026-01-05');
    }

    $entry->data(['title' => 'Title of '.$slug, ...$data]);
    $entry->saveQuietly();

    /** @var Collection $owner */
    $owner = CollectionFacade::findByHandle($collection);
    $structure = $owner->structure();

    if ($structure instanceof CollectionStructure) {
        /** @var Tree $tree */
        $tree = $structure->in($site);
        /** @var list<array<string, mixed>> $branches */
        $branches = $tree->tree();

        // Saving may already have appended the entry; a second branch for it would throw.
        if (! collect($branches)->contains(fn (array $branch): bool => ($branch['entry'] ?? null) === $entry->id())) {
            $tree->tree([...$branches, ['entry' => $entry->id()]]);
        }

        $tree->save();
    }

    Blink::flush();

    return $entry;
}

/**
 * The addresses the `health` sitemap emits for one collection.
 *
 * @return list<string>
 */
function clinicalSitemapLocs(string $collection): array
{
    /** @var Statamic\Sites\Site $site */
    $site = Site::get('health');
    Site::setCurrent($site->handle());

    /** @var list<string> $locs */
    $locs = collect(app(SourceResolver::class)->resolve($site))
        ->filter(fn (Source $source): bool => $source->isCollection() && $source->collection === $collection)
        ->flatMap(fn (Source $source): array => collect(app(UrlIterator::class)->forSource($source))
            ->map(fn (SitemapamicUrl $url): string => $url->loc)
            ->all())
        ->values()
        ->all();

    return $locs;
}

/** The absolute address of an entry. */
function clinicalSitemapAddress(EntryInstance $entry): string
{
    $url = $entry->url();

    return URL::makeAbsolute(is_string($url) ? $url : throw new UnexpectedValueException('The entry has no address.'));
}

/**
 * Save a person who may have a public provider profile page.
 *
 * @param  array<string, mixed>  $data  Data that overrides the defaults.
 */
function clinicalSitemapProvider(string $slug, array $data = []): EntryInstance
{
    return clinicalSitemapEntry('people', 'default', $slug, [
        'uams_worker_query' => true,
        'uams_worker_subtype' => 'employee',
        'uams_employee_subtype' => 'regular',
        'trainee_type' => 'none',
        'clinical_role_query' => true,
        'direct_patient_care_query' => true,
        'clinical_locations' => [clinicalSitemapEntry('clinical_locations', 'health', $slug.'-location')->id()],
        'credentials' => ['md'],
        ...$data,
    ]);
}

beforeEach(function (): void {
    foreach (['clinical_locations', 'clinical_resources', 'people'] as $collection) {
        if (! CollectionFacade::findByHandle($collection)) {
            ContentSubmodule::reportMissing("the `{$collection}` collection");
        }
    }
});

it('lists a public entry and leaves out one a visitor may not open or an editor took out', function (string $collection): void {
    $public = clinicalSitemapEntry($collection, 'health', 'sitemap-public');
    $left = [
        clinicalSitemapEntry($collection, 'health', 'sitemap-editors-only', ['editors_only' => true]),
        clinicalSitemapEntry($collection, 'health', 'sitemap-password', ['password_protected' => true]),
        clinicalSitemapEntry($collection, 'health', 'sitemap-opted-out', ['include_in_xml_sitemap' => false]),
    ];

    $locs = clinicalSitemapLocs($collection);

    expect($locs)->toContain(clinicalSitemapAddress($public));

    foreach ($left as $entry) {
        expect($locs)->not->toContain(clinicalSitemapAddress($entry));
    }
})->with(['clinical_locations', 'clinical_resources'])->coversNothing();

it('lists a provider spotlight only while its provider has a public profile page', function (): void {
    $shown = clinicalSitemapProvider('leonard-mccoy');
    $hidden = clinicalSitemapProvider('christine-chapel', ['editors_only' => true]);

    $shownSpotlight = clinicalSitemapEntry('clinical_resources', 'health', 'spotlight-shown', ['featured_provider' => [$shown->id()]], 'provider_spotlight');
    $hiddenSpotlight = clinicalSitemapEntry('clinical_resources', 'health', 'spotlight-hidden', ['featured_provider' => [$hidden->id()]], 'provider_spotlight');

    expect(clinicalSitemapLocs('clinical_resources'))
        ->toContain(clinicalSitemapAddress($shownSpotlight))
        ->not->toContain(clinicalSitemapAddress($hiddenSpotlight));
})->coversNothing();
