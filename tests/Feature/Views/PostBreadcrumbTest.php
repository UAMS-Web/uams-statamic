<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Globals\GlobalSet as StatamicGlobalSet;
use Statamic\Globals\Variables;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\View\Cascade;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;

uses(TestCase::class);

/** The step that names the site's home page. */
const BREADCRUMB_HOME = ['UAMS Health', '/health'];

/**
 * The step a post's breadcrumb carries between the site home and the post (#2847).
 *
 * WordPress prints the page its Reading settings name as the posts page ("Blog" on the
 * health site) and the post's category on a site that names none (the newsroom). The
 * import records that page as `department_hub_page` in the site's settings, so the
 * template reads it there.
 *
 * Nothing is saved: the post is built in memory, and the settings are changed on a copy.
 * An existing page of the health site stands in for the blog page.
 *
 * No mutable PHP surface: the system under test is the Antlers template
 * `resources/views/layout/breadcrumbs/_breadcrumbs.antlers.html`.
 *
 * @command  php artisan test --compact tests/Feature/Views/PostBreadcrumbTest.php
 */

/**
 * A published page of the health site, which stands in for its blog page.
 *
 * @return array{id: string, title: string, url: string}
 */
function breadcrumbPostsPage(): array
{
    /** @var EntryQueryBuilder $query */
    $query = Entry::query();
    $query->where('collection', 'pages');
    $query->where('site', 'health');
    $query->whereStatus('published');
    /** @var Collection<int, StatamicEntry> $pages */
    $pages = $query->get();

    foreach ($pages as $page) {
        $id = $page->id();
        $title = $page['title'];
        $url = $page->url();

        // The home page is a step of its own, so it cannot stand in for the blog page
        if (\is_string($id) && \is_string($title) && \is_string($url) && $url !== BREADCRUMB_HOME[1]) {
            return ['id' => $id, 'title' => $title, 'url' => $url];
        }
    }

    ContentSubmodule::reportMissing('a published page on the health site');
}

/**
 * Render the breadcrumb of an entry on the health site.
 *
 * @param  array<string, mixed>  $fields  The entry's own fields
 * @param  ?string  $postsPage  The id of the page the site's settings name, or null for none
 */
function renderPostBreadcrumb(string $collection, array $fields, ?string $postsPage): string
{
    Site::setCurrent('health');

    /** @var StatamicEntry $entry */
    $entry = Entry::make();
    $entry->collection($collection);
    $entry->locale('health');
    $entry->slug('zz-breadcrumb');
    $entry->data(['title' => 'Lung Cancer FAQs']);

    // Statamic's own page data, for the entry on its site
    $cascade = app(Cascade::class);
    $cascade->withRequest(Request::create('https://example.test/health/zz-breadcrumb/'));
    $cascade->withSite(Site::get('health'));
    $cascade->withContent($entry);
    $cascade->hydrate();
    /** @var array<string, mixed> $data */
    $data = $cascade->toArray();

    // The settings of the site, naming the posts page or none
    /** @var StatamicGlobalSet $set */
    $set = GlobalSet::findByHandle('uams_multisite_settings');
    /** @var Variables $stored */
    $stored = $set->in('health');
    $settings = clone $stored;
    /** @var Collection<string, mixed> $values */
    $values = $settings->data();
    $settings->data([...$values->all(), 'department_hub_page' => $postsPage]);

    return (string) Antlers::parse(
        '{{ partial:layout/breadcrumbs/breadcrumbs }}',
        [...$data, 'uams_multisite_settings' => $settings->toAugmentedArray(), ...$fields],
        true,
    );
}

/**
 * The text and the link of each step, in order.
 *
 * @return list<array{string, string}>
 */
function breadcrumbSteps(string $html): array
{
    \preg_match_all('/<li.*?<\/li>/s', $html, $items);

    return \array_map(function (string $item): array {
        \preg_match('/href="([^"]*)"/', $item, $link);

        return [\trim((string) \preg_replace('/\s+/', ' ', \strip_tags($item))), $link[1] ?? ''];
    }, $items[0]);
}

const BREADCRUMB_CATEGORIES = [
    ['title' => 'Ask a Doctor', 'url' => '/health/category/ask-a-doctor'],
    ['title' => 'Cancer', 'url' => '/health/category/cancer'],
];

it('shows the posts page of a site that names one, and not the category', function (): void {
    $page = breadcrumbPostsPage();
    $html = renderPostBreadcrumb('posts', ['post_categories' => BREADCRUMB_CATEGORIES], $page['id']);

    expect(breadcrumbSteps($html))->toBe([BREADCRUMB_HOME, [$page['title'], $page['url']]])
        // The same step in the `BreadcrumbList` markup, second after the home page
        ->and($html)->toContain('itemid="'.$page['url'].'"')
        ->and($html)->toContain('<meta itemprop="https://schema.org/position" content="2" />')
        ->and($html)->not->toContain('content="3"');
})->coversNothing();

it('shows the posts page on a post that has no category', function (): void {
    $page = breadcrumbPostsPage();

    expect(breadcrumbSteps(renderPostBreadcrumb('posts', [], $page['id'])))
        ->toBe([BREADCRUMB_HOME, [$page['title'], $page['url']]]);
})->coversNothing();

it('names the posts page by its own title when the post has an alternate one', function (): void {
    $page = breadcrumbPostsPage();

    expect(breadcrumbSteps(renderPostBreadcrumb('posts', ['nav_alt_name' => 'Lung Cancer'], $page['id'])))
        ->toBe([BREADCRUMB_HOME, [$page['title'], $page['url']]]);
})->coversNothing();

it('shows the first category on a site that names no posts page', function (): void {
    expect(breadcrumbSteps(renderPostBreadcrumb('posts', ['post_categories' => BREADCRUMB_CATEGORIES], null)))
        ->toBe([BREADCRUMB_HOME, ['Ask a Doctor', '/health/category/ask-a-doctor']]);
})->coversNothing();

it('adds no step for the posts page to an entry that is not a post', function (): void {
    expect(breadcrumbSteps(renderPostBreadcrumb('pages', [], breadcrumbPostsPage()['id'])))
        ->toBe([BREADCRUMB_HOME]);
})->coversNothing();
