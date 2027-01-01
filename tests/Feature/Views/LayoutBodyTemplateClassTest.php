<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\Taxonomy;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

/**
 * The template-derived `<body>` classes in `layout.antlers.html` (UAMS-Web/uams-statamic#1634).
 * The `template-*` class and the `listing` and `singular` flags read the template the response
 * renders, so an entry that inherits its collection's default gets the same classes as one that
 * stores it. Since UAMS-Web/uams-statamic#1670 the landing flag, and with it the `page-template-*`
 * classes, reads the rendered template too, and no clinical show template is a landing template
 * (UAMS-Web/uams-statamic#1638). The clinical and provider list templates are landing
 * templates (UAMS-Web/uams-statamic#2781).
 *
 * Each case serves a real entry from an isolated Stache through the layout.
 *
 * @command  php artisan test --compact tests/Feature/Views/LayoutBodyTemplateClassTest.php
 */
beforeEach(function (): void {
    // The layout's navigation reads the `pages` structure.
    $pages = CollectionFacade::make('pages');
    $pages->title('Pages');
    $pages->routes('/{slug}');
    $pages->structureContents(['root' => true]);
    $pages->save();

    // One-line templates outside every template list, so these cases exercise the layout alone.
    // A directory of its own per test, so parallel workers never share it.
    $views = sys_get_temp_dir().'/layout-body-views-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($views.'/layout_body');
    File::put($views.'/layout_body/show.antlers.html', '<p>{{ title }}</p>');
    File::put($views.'/layout_body/index.antlers.html', '<p>{{ title }}</p>');
    View::addLocation($views);
    $this->layoutBodyViews = $views;
});

afterEach(function (): void {
    File::deleteDirectory($this->layoutBodyViews);
});

/**
 * Serve one entry through the layout and return its `<body>` classes.
 *
 * @param  string  $collectionTemplate  The collection's default template.
 * @param  array<string, mixed>  $data  The entry's stored data.
 * @param  string  $slug  The entry's slug, distinct per entry within one test.
 * @return list<string> The body classes.
 */
function layoutBodyClasses(string $collectionTemplate, array $data = [], string $slug = 'one'): array
{
    $collection = CollectionFacade::make('layout_body');
    $collection->title('Layout Body');
    $collection->routes('/layout-body/{slug}');
    $collection->template($collectionTemplate);
    $collection->layout('layout');
    $collection->save();

    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    $entry->collection('layout_body');
    $entry->slug($slug);
    $entry->data(['title' => 'Layout Entry', ...$data]);
    $entry->save();

    $html = (string) test()->get('/layout-body/'.$slug)->assertOk()->getContent();
    if (preg_match('/<body\s+class="([^"]*)"/', $html, $match) !== 1) {
        throw new RuntimeException('The served page has no <body class>.');
    }

    return array_values(array_filter(explode(' ', $match[1])));
}

it('gives an inherited template the same template class and singular flag as a stored one', function (): void {
    $inherited = layoutBodyClasses('layout_body/show');

    expect($inherited)->toContain('template-layout_body-show')
        ->and($inherited)->toContain('singular')
        ->and($inherited)->not->toContain('listing')
        ->and($inherited)->toContain('collection-layout_body');
});

it('still gives a stored template its template class and singular flag', function (): void {
    $stored = layoutBodyClasses('layout_body/index', ['template' => 'layout_body/show']);

    expect($stored)->toContain('template-layout_body-show')
        ->and($stored)->toContain('singular')
        ->and($stored)->not->toContain('listing');
});

it('gives an inherited listing template the listing flag instead of singular', function (): void {
    $inherited = layoutBodyClasses('layout_body/index');

    expect($inherited)->toContain('template-layout_body-index')
        ->and($inherited)->toContain('listing')
        ->and($inherited)->not->toContain('singular');
});

it('keeps an inherited clinical show template on the default layout', function (string $template): void {
    // The clinical show views list related entries of their own collection, which must exist.
    $clinical = CollectionFacade::make(explode('/', $template)[0]);
    $clinical->title('Clinical');
    $clinical->save();

    $inherited = layoutBodyClasses($template);

    expect($inherited)->toContain('template-'.str_replace('/', '-', $template))
        ->and($inherited)->toContain('page-template-default')
        ->and($inherited)->not->toContain('page-template-page_landing');
})->with([
    'resource' => 'clinical_resources/show',
    'expertise' => 'clinical_expertise/show',
    'location' => 'clinical_locations/show',
    'provider profile' => 'people/provider/show',
]);

it('gives a clinical list template the landing layout', function (string $template): void {
    // The list views read entries of these collections, which must exist.
    foreach (['clinical_expertise', 'clinical_locations', 'clinical_resources', 'people'] as $handle) {
        $clinical = CollectionFacade::make($handle);
        $clinical->title('Clinical');
        $clinical->save();
    }

    // The location list offers a region filter and a type filter.
    foreach (['regions', 'location_types'] as $handle) {
        /** @var Statamic\Taxonomies\Taxonomy $filter */
        $filter = Taxonomy::make($handle);
        $filter->title('Filter');
        $filter->save();
    }

    $classes = layoutBodyClasses('layout_body/show', ['template' => $template]);

    expect($classes)->toContain('template-'.str_replace('/', '-', $template))
        ->and($classes)->toContain('listing')
        ->and($classes)->toContain('page-template-page_landing')
        ->and($classes)->not->toContain('page-template-default');
})->with([
    'expertise' => 'clinical_expertise/index',
    'location' => 'clinical_locations/index',
    'resource' => 'clinical_resources/index',
    'provider' => 'people/provider/index',
]);

it('keeps a stored clinical show template on the default layout too', function (): void {
    $stored = layoutBodyClasses('layout_body/show', ['template' => 'clinical_resources/show']);

    expect($stored)->toContain('page-template-default')
        ->and($stored)->not->toContain('page-template-page_landing');
});

it('gives the landing flag to pages/page_landing whether it is inherited or stored', function (): void {
    $inherited = layoutBodyClasses('pages/page_landing');
    $stored = layoutBodyClasses('layout_body/show', ['template' => 'pages/page_landing'], 'two');

    expect($inherited)->toContain('template-pages-page_landing')
        ->and($inherited)->toContain('page-template-page_landing')
        ->and($inherited)->not->toContain('page-template-default')
        ->and($stored)->toContain('page-template-page_landing')
        ->and($stored)->not->toContain('page-template-default');
});
