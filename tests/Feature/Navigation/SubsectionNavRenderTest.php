<?php

declare(strict_types=1);

use App\Support\Navigation\SubsectionResolver;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;

uses(TestCase::class);

/**
 * End-to-end render coverage for subsection navigation (UAMS-Web/uams-statamic-archive#52).
 *
 * Exercises the real layout — the brand sub-brand and the primary-nav scoping
 * in `_brand.antlers.html` / `desktop.antlers.html` via the `{{ subsection }}`
 * tag. `withoutVite()` skips the built-asset manifest so the layout renders in
 * CI without an `npm run build` step. Content-gated on the `pages` collection.
 *
 * `about` is flagged as a subsection root; its descendants render with the
 * primary nav scoped to its branch. This is the case the unit tests cannot
 * reach — it caught a real bug where a `:id` tag param broke the whole render.
 *
 * @command  php artisan test --compact tests/Feature/Navigation/SubsectionNavRenderTest.php
 */

/**
 * Skip unless the `pages` collection is present (content submodule).
 */
function subsectionNavRequirePages(): void
{
    if (! Collection::find('pages')) {
        ContentSubmodule::reportMissing('pages collection');
    }
}

/**
 * Extract the desktop primary nav (`#genesis-nav-primary`) region from a page.
 */
function subsectionDesktopNav(string $html): string
{
    $start = strpos($html, 'id="genesis-nav-primary"');

    return $start === false ? '' : substr($html, $start, (int) strpos($html, '</nav>', $start) - $start);
}

it('scopes the primary navigation to the subsection branch on a subsection page', function (): void {
    subsectionNavRequirePages();

    /** @var TestCase $test */
    $test = $this->withoutVite();
    /** @var string $content */
    $content = $test->get('/about')->assertOk()->getContent();
    $nav = subsectionDesktopNav($content);

    // `about` is a subsection root, so the nav scopes to its page-tree branch:
    // a CHILD of `about` is present...
    expect($nav)->toContain('Vision, Mission and Core Values');
    // ...and a top-level SIBLING of `about` ("Educational Programs") is
    // ABSENT. The sibling only appears in the un-scoped full-tree nav, so its
    // absence is what actually proves the `from` scoping happened — without
    // it the assertion would pass even with subsection scoping disabled.
    expect($nav)->not->toContain('Educational Programs');
});

it('renders the unscoped site primary navigation on a page outside any subsection', function (): void {
    subsectionNavRequirePages();

    /** @var TestCase $test */
    $test = $this->withoutVite();
    /** @var string $content */
    $content = $test->get('/')->assertOk()->getContent();
    $nav = subsectionDesktopNav($content);

    // The home page is not within a subsection → the full primary nav, so the
    // top-level sibling that the subsection page hides IS present here.
    expect($nav)->toContain('Educational Programs');
});

it('marks the current page, and names a submenu by its own link', function (): void {
    subsectionNavRequirePages();

    /** @var TestCase $test */
    $test = $this->withoutVite();
    /** @var string $home */
    $home = $test->get('/')->assertOk()->getContent();

    // A top-level page outside every subsection, so its own page keeps the full nav
    preg_match('/<a\b[^>]*\btitle="Educational Programs"[^>]*\bhref="([^"]+)"/', subsectionDesktopNav($home), $link);
    $path = $link[1] ?? '';
    expect($path)->not->toBe('');

    /** @var string $html */
    $html = $test->get($path)->assertOk()->getContent();
    preg_match_all('/<a\b[^>]*\baria-current="page"[^>]*>/', subsectionDesktopNav($html), $current);

    expect($current[0])->toHaveCount(1);
    expect($current[0][0])->toContain('href="'.$path.'"');

    preg_match_all('/<ul class="dropdown-menu" aria-labelledby="([^"]+)"/', subsectionDesktopNav($home), $submenus);
    expect($submenus[1])->not->toBeEmpty();

    foreach ($submenus[1] as $id) {
        expect($home)->toMatch('/<a\s+id="'.preg_quote($id, '/').'"/');
    }
});

it('looks the subsection up once for the brand and both menus (#2273)', function (string $entryId): void {
    subsectionNavRequirePages();

    // Neither page starts a subsection itself, so each lookup walks its ancestors once
    $resolver = new class extends SubsectionResolver
    {
        /** @var list<int|string> */
        public array $walked = [];

        protected function ancestorIds(int|string $entryId): array
        {
            $this->walked[] = $entryId;

            return parent::ancestorIds($entryId);
        }
    };
    app()->instance(SubsectionResolver::class, $resolver);

    $url = mustBeString(mustBe(Entry::class, EntryFacade::find($entryId), 'the page')->url(), 'the page address');

    /** @var TestCase $test */
    $test = $this->withoutVite();
    $test->get($url)->assertOk();
    expect($resolver->walked)->toBe([$entryId]);

    // The next request starts fresh
    $test->get($url)->assertOk();
    expect($resolver->walked)->toBe([$entryId, $entryId]);
})->with([
    'a page below a subsection root' => ['d40fd687-233e-436e-a1b1-c3713a1228fd'],
    'a page outside any subsection' => ['home'],
]);
