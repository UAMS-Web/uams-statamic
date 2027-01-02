<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Pest\Browser\Api\PendingAwaitablePage;
use Statamic\Facades\Antlers;

/*
 | Browser test for the resource links on a phone (#2452). The header hides its text
 | resource links below 768px. A link turned on for the mobile menu must be visible there,
 | reachable by keyboard, and gone again when Escape closes the menu.
 |
 | A static page carries the real resource-nav and mobile menu partials, rendered through
 | Antlers with settings data shaped like a site's, plus the compiled theme stylesheet and
 | script from the Vite manifest, so `npm run build` must be current. The menu takes its
 | Area of Expertise branch, whose links come from the data, so no `content/` is needed.
 |
 | @command vendor/bin/pest tests/Browser/MobileResourceLinksTest.php
 */

$mobileMenuFixture = '';

beforeEach(function () use (&$mobileMenuFixture): void {
    // The area section menu path renders the mobile menu without a navigation.
    config(['navigation.aoe_section_menu' => true]);

    /** @var array<string, array{file: string}> $manifest */
    $manifest = json_decode(File::get(public_path('build/manifest.json')), true);
    $themeCss = '/build/'.($manifest['resources/scss/bootstrap/uams_2020/app.scss']['file'] ?? '');
    $themeJs = '/build/'.($manifest['resources/js/uams_2020/uams-2020-theme-entry.js']['file'] ?? '');

    $body = (string) Antlers::parse(
        '<header class="site-header navbar navbar-expand-sm">{{ partial:layout/header/navbar/resource-nav }}</header>'
        .'{{ partial:layout/navigation/main/mobile }}',
        [
            'logged_in' => false,
            'logged_out' => true,
            'is_within_aoe' => true,
            'aoe_section_nav' => [['url' => '#providers', 'label' => 'Providers']],
            'uams_multisite_settings' => [
                'global_header_resource_navigation' => [
                    ['link_group' => ['url' => '#mychart', 'text' => 'MyChart', 'new_window' => false], 'show_in_mobile_menu' => true],
                    ['link_group' => ['url' => '#giving', 'text' => 'Giving', 'new_window' => false], 'show_in_mobile_menu' => false],
                ],
            ],
        ],
        true,
    );

    $mobileMenuFixture = public_path('__mobile_menu_fixture.html');
    File::put(
        $mobileMenuFixture,
        '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>Mobile menu fixture</title><link rel="stylesheet" href="'.$themeCss.'">'
        .'<script type="module" src="'.$themeJs.'"></script></head><body>'.$body.'</body></html>'
    );
});

afterEach(function () use (&$mobileMenuFixture): void {
    if ($mobileMenuFixture !== '' && File::exists($mobileMenuFixture)) {
        File::delete($mobileMenuFixture);
    }
});

/**
 * The text of every link the visitor can see, in page order, and of the focused element.
 *
 * @param  PendingAwaitablePage  $page  The page returned from visit(), already resized.
 * @return array{links: list<string>, focused: string}
 */
function mobileMenuState(PendingAwaitablePage $page): array
{
    /** @var array{links: list<string>, focused: string} $state */
    $state = $page->script('() => {
        const visible = (el) => {
            const box = el.getBoundingClientRect();
            return box.width > 0 && box.height > 0 && getComputedStyle(el).visibility !== "hidden";
        };
        const named = ["Providers", "MyChart", "Giving"];
        return {
            links: [...document.querySelectorAll("a")].filter(visible).map((el) => el.textContent.trim()).filter((text) => named.includes(text)),
            focused: document.activeElement.getAttribute("title") || document.activeElement.textContent.trim(),
        };
    }');

    return $state;
}

it('shows the chosen resource link in the phone menu and lets the keyboard reach it', function (): void {
    $page = visit('/__mobile_menu_fixture.html');
    $page->resize(375, 800);

    // Closed, the phone view offers none of the text links.
    expect(mobileMenuState($page)['links'])->toBe([]);

    $page->click('[data-mobile-nav-toggler]');

    // Open, the chosen link follows the primary list, and the other one stays out.
    $open = mobileMenuState($page);
    expect($open['links'])->toBe(['Providers', 'MyChart'])
        ->and($open['focused'])->toBe('Providers');

    $page->keys('a[href="#providers"]', 'Tab');
    expect(mobileMenuState($page)['focused'])->toBe('MyChart');

    // Two links share this address, and only the menu's is on screen.
    $page->keys('.mobile-nav-resource a', 'Escape');
    $closed = mobileMenuState($page);
    expect($closed['links'])->toBe([])
        ->and($closed['focused'])->toBe('Toggle Primary navigation');

    assertNoAppJavaScriptErrors($page);
});

it('leaves the desktop header as it was', function (): void {
    $page = visit('/__mobile_menu_fixture.html');
    $page->resize(992, 800);

    expect(mobileMenuState($page)['links'])->toBe(['MyChart', 'Giving']);
});
