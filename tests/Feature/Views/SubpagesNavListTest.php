<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade;
use Statamic\Facades\Entry;
use Statamic\Structures\Page;
use Statamic\Structures\Pages;
use Statamic\Tags\Tags;
use Statamic\View\Cascade;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;
use UAMSWebAetherKnowledgeBase\Entries\KnowledgeBaseEntry;

use function Pest\Laravel\get;
use function Pest\Laravel\withoutVite;

uses(TestCase::class);

/**
 * The "Subpages" list at the foot of a page (UAMS-Web/uams-statamic#2857).
 *
 * @command php artisan test --compact tests/Feature/Views/SubpagesNavListTest.php
 */

/**
 * The published pages of the main site that are not its home page.
 *
 * @return list<Statamic\Entries\Entry>
 */
function subpagesCandidates(): array
{
    $pages = [];

    foreach (Entry::whereCollection('pages') as $entry) {
        $entry = mustBe(Statamic\Entries\Entry::class, $entry, 'a page');

        if ($entry->locale() === 'default' && $entry->published() && $entry->page() !== null && ! in_array($entry->uri(), [null, '/'], true) && ! $entry->get('hide_child_menu')) {
            $pages[] = $entry;
        }
    }

    return $pages;
}

function subpagesHasChildren(Statamic\Entries\Entry $entry): bool
{
    return mustBe(Page::class, $entry->page(), 'the tree page')->hasChildren();
}

/**
 * The addresses of the child pages a guest may see listed.
 *
 * @return list<string>
 */
function subpagesVisibleChildren(Statamic\Entries\Entry $entry): array
{
    $urls = [];

    $children = mustBe(Pages::class, mustBe(Page::class, $entry->page(), 'the tree page')->pages(), 'its child pages')->all();

    foreach (mustBe(Collection::class, $children, 'the child pages')->all() as $page) {
        $child = mustBe(Page::class, $page, 'a child page')->entry();

        if (! $child instanceof Statamic\Entries\Entry || ! $child->published()) {
            continue;
        }

        if ($child->get('hide_from_menu') || $child->get('editors_only') || $child->get('password_protected')) {
            continue;
        }

        $urls[] = mustBeString($child->url(), 'the child address');
    }

    return $urls;
}

/** Whether a knowledge base is mounted under the page, shown or not. */
function subpagesHasMount(Statamic\Entries\Entry $entry): bool
{
    foreach (Entry::whereCollection('knowledge_bases') as $root) {
        $mounts = (array) mustBe(Statamic\Entries\Entry::class, $root, 'a knowledge base')->get(KnowledgeBaseEntry::MOUNT_FIELD);

        if (in_array($entry->id(), $mounts, true)) {
            return true;
        }
    }

    return false;
}

/** The subpage list of a page as a guest is served it, or null where there is none. */
function subpagesSection(string $url): ?string
{
    // The view data is built once for each request in a running site. A test keeps
    // the one made at boot, for the home page address, so it is dropped first.
    app()->forgetInstance(Cascade::class);
    Facade::clearResolvedInstance(Cascade::class);

    withoutVite();
    $html = (string) get($url)->assertOk()->getContent();

    return preg_match('/<section[^>]*\bsubpages-navigation\b.*?<\/section>/s', $html, $match) === 1 ? $match[0] : null;
}

/** @return list<string> */
function subpagesLinks(string $section): array
{
    preg_match_all('/<a\b[^>]*\bhref="([^"]*)"/', $section, $matches);

    return array_map(fn (string $href): string => rtrim($href, '/'), $matches[1]);
}

beforeEach(function (): void {
    if (subpagesCandidates() === []) {
        ContentSubmodule::reportMissing('pages collection');
    }
});

it('shows no list on a page with no child pages', function (): void {
    $leaf = collect(subpagesCandidates())
        ->first(fn (Statamic\Entries\Entry $entry): bool => ! subpagesHasChildren($entry) && ! subpagesHasMount($entry));

    if ($leaf === null) {
        ContentSubmodule::reportNoQualifyingContent('No page without child pages in the content fixture.');
    }

    $leaf = mustBe(Statamic\Entries\Entry::class, $leaf, 'a page without child pages');

    expect(subpagesSection(mustBeString($leaf->url(), 'its address')))->toBeNull();
})->coversNothing();

it('lists the child pages by title, and not the page itself', function (): void {
    $parent = collect(subpagesCandidates())
        ->first(fn (Statamic\Entries\Entry $entry): bool => subpagesVisibleChildren($entry) !== [] && ! subpagesHasMount($entry));

    if ($parent === null) {
        ContentSubmodule::reportNoQualifyingContent('No page with visible child pages in the content fixture.');
    }

    $parent = mustBe(Statamic\Entries\Entry::class, $parent, 'a page with child pages');

    $section = subpagesSection(mustBeString($parent->url(), 'its address'));

    expect($section)->not->toBeNull()
        ->and(subpagesLinks((string) $section))->toBe(subpagesVisibleChildren($parent))
        ->and($section)->not->toContain('<p>');
})->coversNothing();

it('lists a knowledge base mounted under a page', function (): void {
    $leaf = collect(subpagesCandidates())
        ->first(fn (Statamic\Entries\Entry $entry): bool => ! subpagesHasChildren($entry) && ! subpagesHasMount($entry));

    if ($leaf === null) {
        ContentSubmodule::reportNoQualifyingContent('No page without child pages in the content fixture.');
    }

    // The content fixture mounts no knowledge base, so the add-on's tag is stood in
    // for here; what is under test is the host template's use of what it returns.
    $tag = new class extends Tags
    {
        /** @return array<int, array<string, string>> */
        public function index(): array
        {
            return [['title' => 'Mounted guide', 'url' => '/mounted-guide']];
        }
    };
    app('statamic.tags')['mounted_knowledge_bases'] = $tag::class;

    $leaf = mustBe(Statamic\Entries\Entry::class, $leaf, 'a page without child pages');

    expect(subpagesLinks((string) subpagesSection(mustBeString($leaf->url(), 'its address'))))->toBe(['/mounted-guide']);
})->coversNothing();
