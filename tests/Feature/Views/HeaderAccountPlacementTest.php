<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Tests\TestCase;

uses(TestCase::class);

/**
 * #1210: the header account links ("Log in", or the member's name and "Log out") were a
 * second right-aligned child of `#site-header`, drawn underneath the resource-nav bar,
 * which below `lg` (1200px) is absolutely positioned in the same slot. They now render
 * inside the bar, which always renders (#3020).
 *
 * The full header pulls in globals that cannot render headlessly (see
 * MarketingLandingNavTogglesTest), so the bar is rendered from the real partial.
 *
 * @command php artisan test --compact tests/Feature/Views/HeaderAccountPlacementTest.php
 */

/**
 * Render the resource-nav bar, the header's one place for the account, in one toggle state.
 *
 * @param  string|null  $memberName  The signed-in member's name, or null for a guest.
 */
function renderHeaderAccountBar(bool $hideResourceNav, bool $hidePrimaryNav, ?string $memberName): string
{
    $session = $memberName === null
        ? ['logged_in' => false, 'logged_out' => true]
        : ['logged_in' => true, 'logged_out' => false, 'current_user' => ['name' => $memberName]];

    return (string) Antlers::parse('{{ partial:layout/header/navbar/resource-nav :hide_primary_nav="hide_primary_nav" :hide_resource_nav="hide_resource_nav" }}', [
        ...$session,
        'hide_resource_nav' => $hideResourceNav,
        'hide_primary_nav' => $hidePrimaryNav,
        'uams_multisite_settings' => [
            'global_header_resource_navigation_icon' => [],
            'global_header_resource_navigation' => [],
        ],
    ], true);
}

// The account links print only on a site with accounts (UAMS-Web/uams-statamic#2947)
beforeEach(function (): void {
    config(['front_end_accounts.sites' => ['default']]);
});

dataset('nav toggle states', [
    'full chrome' => [false, false],
    'resource links hidden' => [true, false],
    'primary nav hidden' => [false, true],
    'both hidden' => [true, true],
]);

dataset('sessions', [
    'logged out' => [null, '>Log in</a>'],
    'logged in' => ['Montgomery Scott', '>Log out</a>'],
]);

it('renders the account links exactly once, inside the resource-nav bar', function (bool $hideResourceNav, bool $hidePrimaryNav, ?string $memberName, string $link): void {
    $bar = renderHeaderAccountBar($hideResourceNav, $hidePrimaryNav, $memberName);
    $nav = str($bar)->after('<nav class="header-nav"')->before('</nav>')->toString();

    expect(substr_count($bar, 'class="site-header__account '))->toBe(1)
        ->and($nav)->toContain('class="site-header__account ')
        ->and($nav)->toContain($link);
})->with('nav toggle states')->with('sessions');

it('renders the bar in every header, and the account nowhere else in it', function (): void {
    $header = (string) file_get_contents(resource_path('views/layout/header/_header.antlers.html'));
    $inside = str($header)->after('<header')->before('</header>')->toString();

    expect(substr_count($inside, '{{ partial:layout/header/navbar/resource-nav '))->toBe(1)
        ->and($inside)->not->toContain('{{ unless')
        ->and($inside)->not->toContain('{{ if')
        ->and($inside)->not->toContain('navbar/account');
});

it('places the account links after the resource icons and before the mobile menu button', function (): void {
    $bar = renderHeaderAccountBar(false, false, null);

    $search = strpos($bar, 'search-toggler');
    $account = strpos($bar, 'class="site-header__account ');
    $toggler = strpos($bar, 'mobile-menu-toggler');

    expect($search)->toBeInt()
        ->and($account)->toBeInt()
        ->and($toggler)->toBeInt()
        ->and($search < $account && $account < $toggler)->toBeTrue();
});

it('marks the signed-in name for the xl-only rule and keeps the full name in its title', function (): void {
    $bar = renderHeaderAccountBar(false, false, 'Montgomery <Scotty> Scott');

    // header.scss hides `.site-header__account-name` below `xl` (1500px) and cuts it with an
    // ellipsis from there up (#1210); the title is how the cut-off part stays readable.
    expect($bar)->toContain('class="nav-link site-header__account-name" href="/profile" title="Montgomery &lt;Scotty&gt; Scott">Montgomery &lt;Scotty&gt; Scott</a>')
        ->and($bar)->toContain('>Log out</a>')
        ->and($bar)->not->toContain('<Scotty>');
});

it('hides the signed-in name below xl in the header stylesheet', function (): void {
    $scss = (string) file_get_contents(resource_path('scss/bootstrap/uams_2020/uams-supporting/header.scss'));
    $rule = str($scss)->after(".site-header__account-name {\n")->before("\n}\n")->toString();

    expect($rule)->toContain('display: none;')
        ->and($rule)->toContain('@include media-breakpoint-up(xl)')
        ->and($rule)->toContain('text-overflow: ellipsis;');
});
