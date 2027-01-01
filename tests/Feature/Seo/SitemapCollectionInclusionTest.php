<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use MityDigital\Sitemapamic\Support\Configuration;
use PHPUnit\Framework\Assert;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\YAML;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;
use UAMSWeb\Aether\Seo\Sitemaps\SitemapamicDefaults;
use UAMSWeb\Aether\Seo\Sitemaps\SitemapInclusion;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| Sitemap collection inclusion (UAMS-Web/uams-statamic-archive#1402 / UAMS-Web/uams-statamic-archive#1403)
|--------------------------------------------------------------------------
|
| The app sitemap (mitydigital/sitemapamic) emits every routable, front-end
| collection (`pages`, `posts`, `people`, `clinical_expertise` (UAMS-Web/uams-statamic-archive#1402),
| `clinical_locations` and `clinical_resources` (#2523) and `knowledge_bases` (UAMS-Web/uams-statamic-archive#1403)), each gated by the `meta_include_in_xml_sitemap`
| computed so non-public / non-routable / orphaned entries never reach the
| public sitemap.
|
| Two hermetic layers (config + blueprint wiring, always run) and one behavioral
| layer over the registered computeds (skipped without the content submodule,
| which holds the collection configs the computeds attach to).
|
| @command php artisan test --compact tests/Feature/Seo/SitemapCollectionInclusionTest.php
*/

/** Every routable collection that must appear in the sitemap's `collections`. */
const SITEMAP_COLLECTIONS = ['pages', 'posts', 'people', 'clinical_expertise', 'clinical_locations', 'clinical_resources', 'knowledge_bases'];

/** Every blueprint that must surface the per-entry `include_in_xml_sitemap` toggle. */
const SITEMAP_TOGGLE_BLUEPRINTS = [
    'posts/post', 'posts/audio', 'posts/news_release', 'posts/video',
    'people/person',
    'clinical_expertise/basic_page', 'clinical_expertise/landing_page', 'clinical_expertise/clinical_expertise',
    'clinical_locations/basic_page', 'clinical_locations/landing_page', 'clinical_locations/location',
    'clinical_resources/article', 'clinical_resources/audio', 'clinical_resources/document',
    'clinical_resources/infographic', 'clinical_resources/provider_spotlight', 'clinical_resources/video',
    'knowledge_bases/knowledge_base', 'knowledge_bases/topic', 'knowledge_bases/article',
];

it('lists every routable collection in the sitemap collections with taxonomies off', function (): void {
    // Read through Sitemapamic's own resolution of the config, so a '*' or a
    // contextual-taxonomy key in config/sitemapamic.php fails here.
    $collections = app(Configuration::class)->collections();

    expect(array_keys($collections))->toContain(...SITEMAP_COLLECTIONS);

    // Each collection emits its entries but not its attached-taxonomy terms, which would
    // duplicate a term archive (UAMS-Web/uams-statamic-archive#1346): an empty list is
    // entries only.
    foreach (SITEMAP_COLLECTIONS as $handle) {
        expect($collections[$handle])->toBe([]);
    }
});

it('imports the sitemap toggle fieldset into every sitemapped blueprint', function (string $blueprint): void {
    // Without the import, editors get no per-entry opt-out and deleting the wiring
    // would leave every behavioral test green — so assert the import explicitly.
    $parsed = YAML::parse(File::get(servedResourcePath("blueprints/collections/{$blueprint}.yaml")));

    /** @var array<array-key, array{sections?: array<array-key, array{fields?: array<array-key, array<string, mixed>>}>}> $tabs */
    $tabs = $parsed['tabs'] ?? [];

    $imports = collect($tabs)
        ->flatMap(fn ($tab): array => $tab['sections'] ?? [])
        ->flatMap(fn ($section): array => $section['fields'] ?? [])
        ->pluck('import')
        ->filter()
        ->all();

    // A blueprint an add-on serves imports the copy `uams-web/aether-seo` ships, which defines
    // the same `include_in_xml_sitemap` toggle under its namespace
    expect(array_filter($imports, fn (mixed $import): bool => \in_array($import, ['uamsweb_entry_sitemap', 'aether-seo::uamsweb_entry_sitemap'], true)))->not->toBeEmpty();
})->with(SITEMAP_TOGGLE_BLUEPRINTS);

it('gates posts and the clinical collections by private / password / editor toggle', function (string $collection): void {
    if (! Collection::findByHandle($collection)) {
        ContentSubmodule::reportMissing("the `{$collection}` collection");
    }

    $include = SitemapamicDefaults::INCLUDE_HANDLE;
    $toggle = SitemapInclusion::EDITOR_TOGGLE_HANDLE;

    /** @var Statamic\Entries\Entry $public */
    $public = Entry::make();
    /** @var Statamic\Entries\Entry $public */
    $public = $public->collection($collection);
    /** @var Statamic\Entries\Entry $public */
    $public = $public->data([]);

    /** @var Statamic\Entries\Entry $private */
    $private = Entry::make();
    /** @var Statamic\Entries\Entry $private */
    $private = $private->collection($collection);
    /** @var Statamic\Entries\Entry $private */
    $private = $private->data(['editors_only' => true]);

    /** @var Statamic\Entries\Entry $protected */
    $protected = Entry::make();
    /** @var Statamic\Entries\Entry $protected */
    $protected = $protected->collection($collection);
    /** @var Statamic\Entries\Entry $protected */
    $protected = $protected->data(['password_protected' => true]);

    /** @var Statamic\Entries\Entry $optedOut */
    $optedOut = Entry::make();
    /** @var Statamic\Entries\Entry $optedOut */
    $optedOut = $optedOut->collection($collection);
    /** @var Statamic\Entries\Entry $optedOut */
    $optedOut = $optedOut->data([$toggle => false]);

    expect($public->getComputed($include))->toBeTrue()
        ->and($private->getComputed($include))->toBeFalse()
        ->and($protected->getComputed($include))->toBeFalse()
        ->and($optedOut->getComputed($include))->toBeFalse();
})->with(['posts', 'clinical_expertise', 'clinical_locations', 'clinical_resources']);

it('gates people additionally by profile routability', function (): void {
    if (! Collection::findByHandle('people')) {
        ContentSubmodule::reportMissing('the `people` collection');
    }

    $include = SitemapamicDefaults::INCLUDE_HANDLE;

    /** @var Statamic\Entries\Entry $routable */
    $routable = Entry::make();
    /** @var Statamic\Entries\Entry $routable */
    $routable = $routable->collection('people');
    /** @var Statamic\Entries\Entry $routable */
    $routable = $routable->data([]);

    /** @var Statamic\Entries\Entry $nonRoutable */
    $nonRoutable = Entry::make();
    /** @var Statamic\Entries\Entry $nonRoutable */
    $nonRoutable = $nonRoutable->collection('people');
    /** @var Statamic\Entries\Entry $nonRoutable */
    $nonRoutable = $nonRoutable->data(['visibility_level' => 'listed']);

    /** @var Statamic\Entries\Entry $private */
    $private = Entry::make();
    /** @var Statamic\Entries\Entry $private */
    $private = $private->collection('people');
    /** @var Statamic\Entries\Entry $private */
    $private = $private->data(['editors_only' => true]);

    // A routable, public person is listed; a person with no front-end profile page
    // (visibility_level below Full, URI unset) is excluded even though published.
    expect($routable->getComputed($include))->toBeTrue()
        ->and($nonRoutable->getComputed($include))->toBeFalse()
        ->and($private->getComputed($include))->toBeFalse();
});

it('gates knowledge_bases by the editor toggle', function (): void {
    if (! Collection::findByHandle('knowledge_bases')) {
        ContentSubmodule::reportMissing('the `knowledge_bases` collection');
    }

    $include = SitemapamicDefaults::INCLUDE_HANDLE;
    $toggle = SitemapInclusion::EDITOR_TOGGLE_HANDLE;

    // A standalone entry has no unpublished ancestor, so it is included by default;
    // opting out via the editor toggle excludes it. (The orphaned-ancestor gate is
    // covered against a real ancestor chain in KnowledgeBaseCollectionComputedsRegistrarTest
    // and KnowledgeBasesUniversalFoldTest — UAMS-Web/uams-statamic-archive#1455 folded KB onto the universal resolver.)
    /** @var Statamic\Entries\Entry $default */
    $default = Entry::make();
    /** @var Statamic\Entries\Entry $default */
    $default = $default->collection('knowledge_bases');

    /** @var Statamic\Entries\Entry $optedOut */
    $optedOut = Entry::make();
    /** @var Statamic\Entries\Entry $optedOut */
    $optedOut = $optedOut->collection('knowledge_bases');
    /** @var Statamic\Entries\Entry $optedOut */
    $optedOut = $optedOut->data([$toggle => false]);

    expect($default->getComputed($include))->toBeTrue()
        ->and($optedOut->getComputed($include))->toBeFalse();
});
