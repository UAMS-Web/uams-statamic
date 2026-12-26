<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Antlers;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

/**
 * The SEO tags of the layout `<head>` for one entry of each front-end collection, compared
 * with a saved baseline (UAMS-Web/uams-statamic#2323). The title, robots, description and
 * social tags, and canonical link come from the `uams-web/aether-seo` partials the layout
 * includes; this pins what they render with this site's fields and extensions, so a change
 * in the add-on or in the site's configuration shows up as a diff here.
 *
 * The test renders the block of the layout between the Google Tag Manager partial and the
 * font preloads, read from the layout itself, with the entry's own context. The full layout
 * pulls in Vite, schema and admin-bar tags that do not render headlessly.
 *
 * The baseline was first written from the site's own partials, before they were deleted,
 * and the add-on's partials rendered it unchanged. To rewrite it after an intended change,
 * run this file with `SEO_HEAD_BASELINE_WRITE=1` and review the diff.
 *
 * @command php artisan test --compact tests/Feature/Seo/SeoHeadBaselineTest.php
 */
beforeEach(function (): void {
    // The blueprints' asset fields name the `images` container, which the isolated Stache lacks
    Storage::fake('seo_head_images');

    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::make('images');
    $container->disk('seo_head_images');
    $container->save();

    foreach (['pages', 'posts', 'people', 'clinical_locations', 'clinical_expertise'] as $handle) {
        $collection = Collection::make($handle);
        $collection->title($handle);
        $collection->routes('/'.$handle.'/{slug}');
        $collection->save();
    }
});

afterEach(function (): void {
    AssetContainer::find('images')?->delete();
});

/**
 * The head SEO block of the layout: everything between the Google Tag Manager partial and
 * the font preloads.
 */
function seoHeadLayoutBlock(): string
{
    $layout = (string) file_get_contents(resource_path('views/layout.antlers.html'));
    $start = strpos($layout, '{{ partial:layout/header/google_tag_manager }}');
    $end = strpos($layout, '{{# Preload critical font weights');

    if ($start === false || $end === false) {
        throw new RuntimeException('The layout no longer has the markers that bound its head SEO block');
    }

    $start += strlen('{{ partial:layout/header/google_tag_manager }}');

    return substr($layout, $start, $end - $start);
}

/**
 * Persist a published entry on the default site.
 *
 * @param  array<string, mixed>  $data
 */
function seoHeadMakeEntry(string $collection, string $slug, array $data): EntryObject
{
    /** @var EntryObject $entry */
    $entry = Entry::make();
    $entry->collection($collection);
    $entry->locale('default');
    $entry->slug($slug);
    $entry->published(true);
    $entry->data($data);
    $entry->saveQuietly();

    return $entry;
}

/**
 * The SEO tags of a rendered page's `<head>`, one per line, in document order.
 *
 * @return list<string>
 */
function seoHeadTags(string $html): array
{
    // Read only the head, so body markup with the same tag names never counts
    $head = preg_match('#<head>(.*?)</head>#s', $html, $match) === 1 ? $match[1] : '';

    preg_match_all(
        '#<title>.*?</title>|<meta\s+(?:name|property)="(?:description|robots|keywords|og:[a-z_:]+|twitter:[a-z_:]+)"[^>]*>|<link\s+rel="canonical"[^>]*>#s',
        $head,
        $tags
    );

    return array_map(static fn (string $tag): string => (string) preg_replace('/\s+/', ' ', trim($tag)), $tags[0]);
}

it('renders the head SEO tags of a page of each collection as the baseline records', function (string $collection, array $data): void {
    /** @var array<string, mixed> $data */
    $entry = seoHeadMakeEntry($collection, 'seo-head-'.str_replace('_', '-', $collection), $data);

    // The page's context as the layout sees it: the entry's values, the site and the URL
    /** @var Statamic\Sites\Site $site */
    $site = Site::default();
    /** @var array<string, mixed> $values */
    $values = $entry->toAugmentedArray();
    $context = array_merge($values, [
        'site' => $site,
        'current_url' => $entry->absoluteUrl(),
    ]);

    // Make the host part of every absolute URL stable across machines
    /** @var string $appUrl */
    $appUrl = config('app.url');
    $tags = array_map(
        static fn (string $tag): string => str_replace(rtrim($appUrl, '/'), 'https://site.test', $tag),
        seoHeadTags('<head>'.Antlers::parse(seoHeadLayoutBlock(), $context, true).'</head>')
    );

    $baseline = base_path('tests/Fixtures/SeoHead/'.$collection.'.txt');

    if (getenv('SEO_HEAD_BASELINE_WRITE') === '1') {
        file_put_contents($baseline, implode("\n", $tags)."\n");
    }

    expect($tags)->not->toBeEmpty()
        ->and(implode("\n", $tags)."\n")->toBe((string) file_get_contents($baseline));
})->with([
    'a page' => ['pages', [
        'title' => 'Starfleet Medical & Research',
        'excerpt' => 'Leonard McCoy leads <em>sickbay</em> aboard the Enterprise.',
    ]],
    'a post' => ['posts', [
        'title' => 'Enterprise Returns to Earth',
        'excerpt' => 'Montgomery Scott reports the refit is complete.',
    ]],
    'a person' => ['people', [
        'title' => 'Nyota Uhura',
        'bio_short' => 'Communications officer.',
    ]],
    'a location' => ['clinical_locations', [
        'title' => 'Sickbay Clinic',
        'address' => ['city' => 'Little Rock', 'state_province_region' => 'Arkansas'],
    ]],
    'an Area of Expertise' => ['clinical_expertise', [
        'title' => 'Xenobiology',
        'excerpt' => 'Care for patients from every known species.',
        'alternate_name' => [
            ['type' => 'new_set', 'enabled' => true, 'text' => 'Exobiology'],
            ['type' => 'new_set', 'enabled' => true, 'text' => 'Alien, Medicine'],
        ],
    ]],
])->coversNothing();
