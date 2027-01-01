<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Tests\TestCase;

uses(TestCase::class);

// The area section menu path renders the mobile menu without a navigation.
beforeEach(function (): void {
    config(['navigation.aoe_section_menu' => true]);
});

/**
 * Coverage for the mobile menu's resource links (#2452). The header hides its text
 * resource links below `sm`, so the ones whose `show_in_mobile_menu` toggle is on are
 * listed in the mobile menu, in their own labeled group below the primary list.
 *
 * The real mobile menu partial is rendered with injected settings data. It takes the
 * Area of Expertise branch, whose links come from the data too, so the primary list
 * needs no `pages` collection.
 *
 * Each test is marked `coversNothing()`: its subject is an Antlers partial, not a class.
 *
 * @command php artisan test --compact tests/Feature/Views/MobileResourceLinksTest.php
 */

/**
 * One text resource link row. A null toggle leaves the key out, as in a row stored
 * before the toggle existed.
 *
 * @return array<string, mixed>
 */
function mobileResourceRow(string $text, string $url, ?bool $inMobileMenu, bool $newWindow = false): array
{
    $row = [
        'type' => 'new_text_link',
        'enabled' => true,
        'link_group' => ['text' => $text, 'url' => $url, 'new_window' => $newWindow],
    ];

    return $inMobileMenu === null ? $row : [...$row, 'show_in_mobile_menu' => $inMobileMenu];
}

/**
 * Render the mobile menu with the given text resource links.
 *
 * @param  array<int, array<string, mixed>>  $links
 * @param  array<string, mixed>  $data  Further view data, such as `hide_resource_nav`.
 */
function renderMobileMenu(array $links, array $data = []): string
{
    return (string) Antlers::parse('{{ partial:layout/navigation/main/mobile }}', [
        'is_within_aoe' => true,
        'aoe_section_nav' => [['url' => '/heart/providers', 'label' => 'Providers']],
        'uams_multisite_settings' => [
            'global_header_resource_navigation' => $links,
            'global_header_resource_navigation_icon' => [
                ['link_group' => ['link' => '/emergency', 'link_text' => 'Emergency Room', 'link_class' => 'emergency-link']],
            ],
        ],
        ...$data,
    ], true);
}

it('lists only the links turned on, in a labeled group below the primary list', function (): void {
    $html = renderMobileMenu([
        mobileResourceRow('UAMS.edu', 'https://uams.edu/', null),
        mobileResourceRow('MyChart', 'https://mychart.example.org/', true),
        mobileResourceRow('Giving', 'https://giving.example.org/', false),
    ]);

    expect($html)->toContain('role="group" aria-label="Resource links"')
        ->and(substr_count($html, 'class="mobile-nav-resource"'))->toBe(1)
        ->and($html)->toContain('href="https://mychart.example.org/"')
        ->and($html)->not->toContain('UAMS.edu')
        ->and($html)->not->toContain('Giving')
        // The ER link stays in the header's icon bar, which phones do show.
        ->and($html)->not->toContain('Emergency Room')
        ->and((int) strpos($html, 'MyChart'))->toBeGreaterThan((int) strpos($html, 'Providers'));
})->coversNothing();

it('leaves the group out when there is nothing to list', function (array $links, array $data): void {
    /** @var array<int, array<string, mixed>> $links */
    /** @var array<string, mixed> $data */
    $html = renderMobileMenu($links, $data);

    expect($html)->toContain('Providers')
        ->and($html)->not->toContain('mobile-nav-resource')
        ->and($html)->not->toContain('MyChart');
})->with([
    'no links' => [[], []],
    'no link turned on' => [[
        mobileResourceRow('MyChart', 'https://mychart.example.org/', false),
        mobileResourceRow('MyChart', 'https://mychart.example.org/', null),
    ], []],
    'the page hides its resource links' => [
        [mobileResourceRow('MyChart', 'https://mychart.example.org/', true)],
        ['hide_resource_nav' => true],
    ],
])->coversNothing();

it('opens a link in a new window only when it is set to', function (bool $newWindow): void {
    $html = renderMobileMenu([mobileResourceRow('MyChart', 'https://mychart.example.org/', true, $newWindow)]);

    expect(str_contains($html, 'target="_blank"'))->toBe($newWindow)
        ->and(str_contains($html, 'rel="noopener noreferrer"'))->toBe($newWindow)
        ->and(str_contains($html, 'opens in new window'))->toBe($newWindow);
})->with(['new window' => true, 'same window' => false])->coversNothing();

it('keeps every text link in the header, whatever its toggle says', function (): void {
    $html = (string) Antlers::parse('{{ partial:layout/header/navbar/resource-nav }}', [
        'uams_multisite_settings' => [
            'global_header_resource_navigation' => [
                mobileResourceRow('UAMS.edu', 'https://uams.edu/', null),
                mobileResourceRow('MyChart', 'https://mychart.example.org/', true),
                mobileResourceRow('Giving', 'https://giving.example.org/', false),
            ],
        ],
    ], true);

    expect($html)->toContain('UAMS.edu', 'MyChart', 'Giving');
})->coversNothing();

it("passes the page's own setting from the header to the mobile menu", function (): void {
    expect((string) file_get_contents(resource_path('views/layout/header/_header.antlers.html')))
        ->toContain('{{ partial:layout/navigation/main/mobile :hide_resource_nav="$hide_resource_nav" }}');
})->coversNothing();
