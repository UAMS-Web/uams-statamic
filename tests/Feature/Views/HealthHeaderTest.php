<?php

declare(strict_types=1);

use App\Tags\HealthHeader;
use Statamic\Facades\Antlers;
use Statamic\Facades\Site;
use Tests\TestCase;

uses(TestCase::class);

covers(HealthHeader::class);

/**
 * UAMS-Web/uams-statamic#2862: the health site header offers a guest no "Log in"
 * link and shows the emergency room icon alone. Other sites are unchanged. The icon is
 * the stored one, as on WordPress (UAMS-Web/uams-statamic#2906).
 */
function renderSiteHeaderBar(string $site, bool $loggedIn = false, ?string $icon = 'fas fa-ambulance'): string
{
    Site::setCurrent($site);

    return (string) Antlers::parse(
        '{{ partial:layout/header/navbar/resource-nav :hide_primary_nav="off" :hide_resource_nav="off" }}',
        [
            'off' => false,
            'logged_in' => $loggedIn,
            'logged_out' => ! $loggedIn,
            'current_user' => ['name' => 'Montgomery Scott'],
            'uams_multisite_settings' => [
                'global_header_resource_navigation' => [],
                'global_header_resource_navigation_icon' => [
                    ['link_group' => ['link' => '/emergency', 'link_text' => 'Emergency Room', 'link_class' => 'emergency-link', 'icon' => $icon]],
                ],
            ],
        ],
        true,
    );
}

it('drops "Log in" and the "ER" label on a site under /health/', function (string $site): void {
    $html = renderSiteHeaderBar($site);

    expect($html)->not->toContain('>Log in</a>')
        ->and($html)->not->toContain('resource-nav-label')
        ->and($html)->toContain('aria-label="Emergency Room"')
        ->and($html)->toContain('<i class="fas fa-ambulance" aria-hidden="true"></i><span class="sr-only">Emergency Room</span>')
        ->and($html)->not->toContain('fa-hospital-symbol')
        ->and($html)->toContain('class="search-toggler"');
})->with(['health', 'health_nicu']);

it('shows the stored emergency icon on the health site, and the ambulance where none is stored', function (?string $icon, string $shown): void {
    expect(renderSiteHeaderBar('health', icon: $icon))->toContain('<i class="'.$shown.'" aria-hidden="true"></i>');
})->with([
    'another stored icon' => ['fas fa-first-aid', 'fas fa-first-aid'],
    'no icon' => [null, 'fas fa-ambulance'],
    'an empty icon' => ['', 'fas fa-ambulance'],
]);

it('keeps both on another site', function (string $site): void {
    $html = renderSiteHeaderBar($site);

    expect($html)->toContain('>Log in</a>')
        ->and($html)->toContain('<span class="resource-nav-label">ER</span>')
        ->and($html)->not->toContain('aria-label="Emergency Room"');
})->with(['default', 'health_professions', 'health_literacy']);

it('still shows a signed-in member the way out on the health site', function (): void {
    expect(renderSiteHeaderBar('health', loggedIn: true))->toContain('>Log out</a>');
});
