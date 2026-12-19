<?php

declare(strict_types=1);

use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\Tree;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

/**
 * The logo category archive (`resources/views/logos_item_categories/show.antlers.html`)
 * leaves "Editors Only" entries out of both of its lists, its subcategories and
 * its logo items, for every reader (#2037). The page is public and statically
 * cached, so a hidden entry must not appear in it at all.
 *
 * Built hermetically on the `PeopleGroupsHierarchyTest` pattern: a parent
 * category with two children and two items, one of each Editors Only.
 *
 * @command php artisan test --compact tests/Feature/Views/LogoCategoryArchiveEditorsOnlyTest.php
 */
covers();

/**
 * Seed a parent category with a public and an Editors Only child, and the given items.
 *
 * @param  list<array{0: string, 1: string, 2: bool}>  $items  Each item's id, title and Editors Only switch.
 */
function seedLogoArchiveEditorsOnly(array $items): void
{
    /** @var StatamicCollection $categories */
    $categories = Collection::make('logos_item_categories');
    $categories->structureContents(['root' => false]);
    $categories->save();

    foreach ([
        ['lc-parent', 'colleges', 'Colleges', false],
        ['lc-public', 'colleges-public', 'College of Medicine', false],
        ['lc-staff', 'colleges-staff', 'College of Staff Drafts', true],
    ] as [$id, $slug, $title, $editorsOnly]) {
        /** @var StatamicEntry $entry */
        $entry = Entry::make();
        $entry->collection('logos_item_categories');
        $entry->id($id);
        $entry->slug($slug);
        $entry->data(array_filter(['title' => $title, 'editors_only' => $editorsOnly]));
        $entry->save();
    }

    /** @var StatamicCollection $structured */
    $structured = Collection::find('logos_item_categories');
    /** @var CollectionStructure $structure */
    $structure = $structured->structure();
    /** @var Tree $tree */
    $tree = $structure->makeTree('default', [
        ['entry' => 'lc-parent', 'children' => [
            ['entry' => 'lc-public'],
            ['entry' => 'lc-staff'],
        ]],
    ]);
    $tree->save();

    // The `parent` index is read when an entry saves, so save the children again
    // now that the tree places them under the parent.
    foreach (['lc-public', 'lc-staff'] as $childId) {
        $child = Entry::find($childId);

        if ($child instanceof StatamicEntry) {
            $child->save();
        }
    }

    /** @var StatamicCollection $logoItems */
    $logoItems = Collection::make('logo_list_items');
    $logoItems->save();

    foreach ($items as [$id, $title, $editorsOnly]) {
        /** @var StatamicEntry $item */
        $item = Entry::make();
        $item->collection('logo_list_items');
        $item->id($id);
        $item->slug($id);
        $item->data(array_filter(['title' => $title, 'logos_item_categories' => ['lc-parent'], 'editors_only' => $editorsOnly]));
        $item->save();
    }
}

/**
 * Render the archive for the parent category.
 *
 * @return string The rendered markup.
 */
function renderLogoArchiveEditorsOnly(): string
{
    $category = Entry::find('lc-parent');

    if (! $category instanceof StatamicEntry) {
        throw new RuntimeException('The parent category should exist.');
    }

    return (string) Antlers::parse(
        (string) file_get_contents(resource_path('views/logos_item_categories/show.antlers.html')),
        mustBeArray($category->toAugmentedArray(), 'the category entry'),
        true,
    );
}

it('leaves an Editors Only subcategory and logo item out of the archive', function (): void {
    seedLogoArchiveEditorsOnly([
        ['li-public', 'Public Logo', false],
        ['li-staff', 'Staff Only Logo', true],
    ]);

    $html = renderLogoArchiveEditorsOnly();

    expect($html)->toContain('College of Medicine')
        ->and($html)->not->toContain('College of Staff Drafts')
        ->and($html)->toContain('Public Logo')
        ->and($html)->not->toContain('Staff Only Logo');
});

it('shows the empty message when every logo item is Editors Only', function (): void {
    seedLogoArchiveEditorsOnly([
        ['li-staff', 'Staff Only Logo', true],
    ]);

    $html = renderLogoArchiveEditorsOnly();

    expect($html)->toContain('No items are listed in this category yet.')
        ->and($html)->not->toContain('logo-category__items')
        ->and($html)->not->toContain('Staff Only Logo');
});
