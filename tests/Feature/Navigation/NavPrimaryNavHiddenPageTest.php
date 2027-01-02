<?php

declare(strict_types=1);

use App\Support\Navigation\SubsectionResolver;
use App\Tags\AoeSectionMenu;
use App\Tags\NavItemExcluded;
use Statamic\Facades\Antlers;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Nav;
use Statamic\Facades\User as UserFacade;
use Statamic\Structures\NavTree;
use Tests\Support\StacheIsolatedTestCase;

/**
 * Renders the shipped desktop and mobile primary-nav templates over a hand-listed
 * `primary_navigation`, on a page whose own flags are set. A URL item has no
 * `hide_from_menu`, `password_protected` or `editors_only` of its own, so an
 * unguarded name resolves to the viewed page's value (UAMS-Web/uams-statamic#2849).
 * A hand-listed entry prints even when hidden from menus (UAMS-Web/uams-statamic#2850).
 */
uses(StacheIsolatedTestCase::class);

covers(NavItemExcluded::class, AoeSectionMenu::class);

beforeEach(function (): void {
    $collection = Collection::make('nh_pages');
    $collection->routes('{slug}');
    $collection->save();

    $flags = [
        'pub' => [],
        'hide' => ['hide_from_menu' => true],
        'pass' => ['password_protected' => true],
        'priv' => ['editors_only' => true],
    ];

    foreach ($flags as $slug => $data) {
        /** @var Statamic\Entries\Entry $entry */
        $entry = Entry::make();
        $entry->collection('nh_pages');
        $entry->id("nh-{$slug}");
        $entry->slug($slug);
        $entry->published(true);
        $entry->data(['title' => ucfirst($slug)] + $data);
        $entry->save();
    }

    /** @var Statamic\Structures\Nav $nav */
    $nav = Nav::make('primary_navigation');
    $nav->title('Primary');
    $nav->save();

    /** @var NavTree $tree */
    $tree = $nav->makeTree('default', [
        ['entry' => 'nh-pub'],
        ['entry' => 'nh-hide'],
        ['entry' => 'nh-pass'],
        ['entry' => 'nh-priv'],
        ['title' => 'Typed', 'url' => '/typed'],
    ]);
    $tree->save();

    UserFacade::shouldReceive('current')->andReturn(null);
});

/**
 * The link texts the shipped template prints for a guest viewing a page with
 * these values.
 *
 * @param  array<string, mixed>  $page
 * @return list<string>
 */
function navHiddenPageLinks(string $view, array $page): array
{
    $template = (string) file_get_contents(
        resource_path("views/layout/navigation/main/{$view}.antlers.html")
    );

    $html = (string) Antlers::parse($template, $page + [
        'uams_multisite_settings' => ['manual_primary_navigation' => true],
        'is_within_aoe' => false,
        'hide_resource_nav' => true,
    ], true);

    preg_match_all('/<a\b[^>]*>\s*(?:<span\b[^>]*>)?\s*([^<]*?)\s*(?:<\/span>)?\s*<\/a>/', $html, $matches);

    return $matches[1];
}

it('prints typed-URL and hidden hand-listed items, whatever the viewed page sets', function (string $view, array $page): void {
    expect(navHiddenPageLinks($view, mustBeStringKeyed($page, 'the page values')))->toBe(['Pub', 'Hide', 'Typed']);
})->with(['desktop', 'mobile'])->with([
    'a plain page' => [[]],
    'a page hidden from menus' => [['hide_from_menu' => true]],
    'a password-protected page' => [['password_protected' => true]],
    'an Editors Only page' => [['editors_only' => true, 'entry_id' => 'nh-priv']],
]);

it('leaves a hidden entry out of the page-tree navigation', function (?string $handle, bool $excluded): void {
    $out = (string) Antlers::parse(
        '{{ if {nav_item_excluded id="nh-hide" :handle="handle"} }}out{{ else }}in{{ /if }}',
        ['handle' => $handle],
        true,
    );

    expect($out)->toBe($excluded ? 'out' : 'in');
})->with([
    'the page tree' => ['collection::pages', true],
    'no handle, which the nav tag reads as the page tree' => [null, true],
    'the hand-listed navigation' => ['primary_navigation', false],
]);

it('keeps an item whose entry cannot be found', function (): void {
    $out = (string) Antlers::parse('{{ if {nav_item_excluded id="nh-missing"} }}out{{ else }}in{{ /if }}', [], true);

    expect($out)->toBe('in');
});

it('prints the main menu on an area of expertise page until the section menu is switched on', function (string $view): void {
    $page = [
        'id' => 'nh-pub',
        'is_within_aoe' => true,
        'aoe_section_nav' => [['url' => '/heart/providers', 'label' => 'Providers']],
    ];

    // The main menu is never scoped to an area page, which is not in the pages tree.
    $this->mock(SubsectionResolver::class)->shouldNotReceive('resolveRoot');

    expect(navHiddenPageLinks($view, $page))->toBe(['Pub', 'Hide', 'Typed']);

    config(['navigation.aoe_section_menu' => true]);

    expect(navHiddenPageLinks($view, $page))->toBe(['Providers']);
})->with(['desktop', 'mobile']);

it('keeps an item whose id is neither a string nor an integer', function (): void {
    $out = (string) Antlers::parse('{{ if {nav_item_excluded :id="bad"} }}out{{ else }}in{{ /if }}', ['bad' => ['nh-hide']], true);

    expect($out)->toBe('in');
});

it('looks an integer id up as a string', function (): void {
    Entry::shouldReceive('find')->once()->with(Mockery::on(fn (mixed $id): bool => $id === '5'))->andReturn(null);

    $out = (string) Antlers::parse('{{ if {nav_item_excluded :id="number"} }}out{{ else }}in{{ /if }}', ['number' => 5], true);

    expect($out)->toBe('in');
});
