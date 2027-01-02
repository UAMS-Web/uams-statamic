<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Nav;
use Statamic\Structures\NavTree;
use Tests\Support\StacheIsolatedTestCase;

/**
 * The desktop primary nav prints the markup the WordPress health menu prints
 * (UAMS-Web/uams-statamic#2949): the `menu-item` class set, the text inside
 * `<span itemprop="name">`, and an `id` on a link only where it owns a submenu.
 *
 * @command  php artisan test --compact tests/Feature/Navigation/DesktopNavWordPressMarkupTest.php
 */
uses(StacheIsolatedTestCase::class);

/**
 * Render the real desktop partial over a manual nav of one leaf and one parent with a child.
 */
function desktopNavMarkup(): string
{
    $collection = Collection::make('dn_pages');
    $collection->routes('{slug}');
    $collection->save();

    foreach ([['dn-leaf', 'leaf', 'Leaf'], ['dn-parent', 'parent', 'Parent'], ['dn-child', 'child', 'Child']] as [$id, $slug, $title]) {
        /** @var Statamic\Entries\Entry $entry */
        $entry = Entry::make();
        $entry->collection('dn_pages');
        $entry->id($id);
        $entry->slug($slug);
        $entry->published(true);
        $entry->data(['title' => $title]);
        $entry->save();
    }

    /** @var Statamic\Structures\Nav $nav */
    $nav = Nav::make('primary_navigation');
    $nav->title('DN Manual');
    $nav->save();
    /** @var NavTree $tree */
    $tree = $nav->makeTree('default', [
        ['id' => 'dn-leaf-item', 'entry' => 'dn-leaf'],
        ['id' => 'dn-parent-item', 'entry' => 'dn-parent', 'children' => [['id' => 'dn-child-item', 'entry' => 'dn-child']]],
    ]);
    $tree->save();

    return (string) Antlers::parse(
        '{{ partial:layout/navigation/main/desktop }}',
        ['uams_multisite_settings' => ['manual_primary_navigation' => true]],
        true,
    );
}

it('gives every item the WordPress menu classes and keeps dropdown on a parent only', function (): void {
    $html = desktopNavMarkup();

    expect(preg_match_all('/<li[^>]*class="([^"]*)"/', $html, $m))->toBe(3);
    // Leaf, parent, child.
    expect($m[1][0])->toBe('menu-item menu-item-type-custom menu-item-object-custom nav-item')
        ->and($m[1][1])->toBe('menu-item menu-item-type-custom menu-item-object-custom nav-item dropdown')
        ->and($m[1][2])->toBe('menu-item menu-item-type-custom menu-item-object-custom nav-item');
})->coversNothing();

it('wraps each link text in the schema name span', function (): void {
    $html = desktopNavMarkup();

    foreach (['Leaf', 'Parent', 'Child'] as $title) {
        expect($html)->toContain('<span itemprop="name">'.$title.'</span></a>');
    }
})->coversNothing();

it('puts an id on a link only when it owns a submenu, and the submenu names it', function (): void {
    $html = desktopNavMarkup();

    expect($html)->toMatch('/<a\s[^>]*\bid="menu-link-[^"]+"/');
    expect(preg_match_all('/<a\s[^>]*\bid="(menu-link-[^"]+)"/', $html, $ids))->toBe(1);
    expect($html)->toContain('aria-labelledby="'.$ids[1][0].'"');
    // The leaf and the child links carry no id.
    expect(preg_match_all('/<a\s[^>]*\bid=/', $html))->toBe(1);
})->coversNothing();
