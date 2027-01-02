<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\Fieldset;
use Statamic\Facades\YAML;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Tests\TestCase;

uses(TestCase::class);

/**
 * UAMS-Web/uams-statamic-archive#1173 — marketing-landing nav toggles (Option B: chrome-on by default, opt-in
 * hide toggles).
 *
 * A landing page may hide the primary navigation and/or the header's resource links for
 * a distraction-free campaign layout, under any title option. Both toggles default off,
 * so every other page renders the full chrome unchanged. The two toggles are independent:
 * hiding only the resource links must NOT remove the mobile primary-nav hamburger (its
 * sole toggler lives in the resource-nav bar), or the primary nav, kept on, would be
 * unreachable on mobile. Search stays whatever a page hides (UAMS-Web/uams-statamic#3020).
 *
 * The full layout/header pulls in globals, the `{{ nav }}` tag, and a Stache
 * warm that cannot render headlessly (the same constraint documented in
 * LayoutMarkupAttributesTest), so the visibility LOGIC is rendered from a single
 * self-contained template that MIRRORS the real computation + guard chain —
 * driven by the actual editor inputs (`title_options` + the toggle group). Every
 * mirrored expression is then source-guarded against the real templates, so a
 * divergence, a polarity flip, or a silent removal fails here.
 *
 * @command php artisan test --compact tests/Feature/Views/MarketingLandingNavTogglesTest.php
 */

/** Absolute path to a real template under this worktree's resources/views. */
function landingNavView(string $relative): string
{
    return __DIR__.'/../../../resources/views/'.$relative;
}

/**
 * Render the full marketing-landing chrome-suppression chain from a template that
 * mirrors, in order: the `$hide_*` flag computation (layout.antlers.html), the
 * resource-nav bar with its links (gated on `$hide_resource_nav`), its search link (never
 * gated) and the mobile hamburger (gated separately on `$hide_primary_nav`), the
 * primary-nav guard (_header), and the primary-nav skip-link guard (layout.antlers.html).
 * Sub-partials are replaced by sentinels; the guard expressions are byte-for-byte
 * the real ones.
 *
 * @param  array<string, mixed>  $data  Editor inputs: `title_options` + the
 *                                      `header_marketing_landing_page` group.
 * @return array<string, bool> Presence of each chrome region in the output.
 */
function renderLandingChrome(array $data): array
{
    $tpl = <<<'ANT'
{{ $hide_primary_nav = ( header_marketing_landing_page:hide_primary_nav ) }}
{{ $hide_resource_nav = ( header_marketing_landing_page:hide_resource_nav ) }}
[RESBAR{{ unless $hide_resource_nav }}+LINKS{{ /unless }}+SEARCH{{ unless $hide_primary_nav }}+HAMBURGER{{ /unless }}]
{{ unless $hide_primary_nav }}[PRIMARY][CRUMBS]{{ /unless }}
{{ unless $hide_primary_nav }}[SKIP_PRIMARY]{{ /unless }}[SKIP_MAIN]
ANT;

    $out = (string) Antlers::parse($tpl, $data, true);

    return [
        'resource_bar' => str_contains($out, '[RESBAR'),
        'resource_links' => str_contains($out, '+LINKS'),
        'search' => str_contains($out, '+SEARCH'),
        'hamburger' => str_contains($out, '+HAMBURGER'),
        'primary' => str_contains($out, '[PRIMARY]'),
        'skip_primary' => str_contains($out, '[SKIP_PRIMARY]'),
        'skip_main' => str_contains($out, '[SKIP_MAIN]'),
        'breadcrumbs' => str_contains($out, '[CRUMBS]'),
    ];
}

it('renders full chrome on a default marketing-landing page (no editor action)', function (): void {
    $chrome = renderLandingChrome([
        'title_options' => 'marketing-landing-page',
        'header_marketing_landing_page' => [],
    ]);

    // Identical to today: every region shows.
    expect($chrome)->toBe([
        'resource_bar' => true,
        'resource_links' => true,
        'search' => true,
        'hamburger' => true,
        'primary' => true,
        'skip_primary' => true,
        'skip_main' => true,
        'breadcrumbs' => true,
    ]);
});

it('hides the primary nav, breadcrumbs and resource links under any title option, and keeps search', function (string $titleOption): void {
    $chrome = renderLandingChrome([
        'title_options' => $titleOption,
        'header_marketing_landing_page' => ['hide_primary_nav' => true, 'hide_resource_nav' => true],
    ]);

    // UAMS-Web/uams-statamic#2851 and #3020
    expect($chrome)->toBe([
        'resource_bar' => true,
        'resource_links' => false,
        'search' => true,
        'hamburger' => false,
        'primary' => false,
        'skip_primary' => false,
        'skip_main' => true,
        'breadcrumbs' => false,
    ]);
})->with(['graphic', 'hero', 'hidden', 'marketing-landing-page']);

it('leaves a page without the setting unchanged', function (string $titleOption): void {
    $chrome = renderLandingChrome(['title_options' => $titleOption]);

    expect($chrome)->not->toContain(false);
})->with(['graphic', 'hero', 'hidden', 'marketing-landing-page']);

it('hides the primary nav (and its skip link + mobile hamburger) when hide_primary_nav is on', function (): void {
    $chrome = renderLandingChrome([
        'title_options' => 'marketing-landing-page',
        'header_marketing_landing_page' => ['hide_primary_nav' => true],
    ]);

    // Primary nav gone, along with its now-dangling controls...
    expect($chrome['primary'])->toBeFalse()
        ->and($chrome['skip_primary'])->toBeFalse()
        ->and($chrome['hamburger'])->toBeFalse()
        // ...but the resource bar and its links stay, and the main skip link is intact.
        ->and($chrome['resource_bar'])->toBeTrue()
        ->and($chrome['resource_links'])->toBeTrue()
        ->and($chrome['skip_main'])->toBeTrue();
});

it('hides the resource links but KEEPS search, the mobile hamburger and the primary nav when hide_resource_nav is on', function (): void {
    $chrome = renderLandingChrome([
        'title_options' => 'marketing-landing-page',
        'header_marketing_landing_page' => ['hide_resource_nav' => true],
    ]);

    // Resource links (MyChart, utility links, icons) gone...
    expect($chrome['resource_links'])->toBeFalse()
        ->and($chrome['search'])->toBeTrue()
        // ...but the bar survives to carry the hamburger, which stays so the still-shown
        // primary nav remains reachable on mobile (the fix for the independent-toggle break).
        ->and($chrome['resource_bar'])->toBeTrue()
        ->and($chrome['hamburger'])->toBeTrue()
        ->and($chrome['primary'])->toBeTrue()
        ->and($chrome['skip_primary'])->toBeTrue();
});

it('prints the resource links and icons of the real bar by the switch, and search always', function (?array $header, bool $links, bool $hamburger): void {
    // The flags come from the real layout, the bar from the real header
    $layout = (string) file_get_contents(landingNavView('layout.antlers.html'));
    preg_match_all('/^\s*(\{\{ \$hide_(?:primary|resource)_nav = .+? \}\})$/m', $layout, $flags);
    expect($flags[1])->toHaveCount(2);

    $headerView = (string) file_get_contents(landingNavView('layout/header/_header.antlers.html'));
    preg_match('/\{\{ partial:layout\/header\/navbar\/resource-nav .+? \}\}/', $headerView, $bar);
    expect($bar)->toHaveCount(1);

    foreach (['hero', 'marketing-landing-page'] as $titleOption) {
        $html = (string) Antlers::parse(implode("\n", [...$flags[1], ...$bar]), [
            'title_options' => $titleOption,
            'header_marketing_landing_page' => $header,
            'logged_in' => false,
            'logged_out' => true,
            'uams_multisite_settings' => [
                'global_header_resource_navigation' => [
                    ['link_group' => ['url' => 'https://mychart.uamshealth.com/', 'text' => 'MyChart', 'new_window' => false]],
                ],
                'global_header_resource_navigation_icon' => [
                    ['link_group' => ['link' => '/emergency/', 'link_text' => 'Emergency Room', 'icon' => 'fas fa-ambulance', 'new_window' => false, 'link_class' => 'emergency-link']],
                ],
            ],
        ], true);

        expect(str_contains($html, '>MyChart</a>'))->toBe($links)
            ->and(str_contains($html, 'emergency-link'))->toBe($links)
            ->and(substr_count($html, 'class="search-toggler"'))->toBe(1)
            ->and(str_contains($html, 'data-mobile-nav-toggler'))->toBe($hamburger);
    }
})->with([
    'no header values' => [null, true, true],
    'both off' => [['hide_primary_nav' => false, 'hide_resource_nav' => false], true, true],
    'resource links hidden' => [['hide_resource_nav' => true], false, true],
    'primary nav hidden' => [['hide_primary_nav' => true], true, false],
    'both hidden' => [['hide_primary_nav' => true, 'hide_resource_nav' => true], false, false],
]);

it('wires the flag computation and skip-link guard into the real layout.antlers.html', function (): void {
    /** @var string $layout */
    $layout = file_get_contents(landingNavView('layout.antlers.html'));

    // The two flag definitions the mirror above depends on (byte-for-byte).
    expect($layout)
        ->toContain('$hide_primary_nav = ( header_marketing_landing_page:hide_primary_nav )')
        ->toContain('$hide_resource_nav = ( header_marketing_landing_page:hide_resource_nav )');

    // The primary-nav skip link is enclosed by the `$hide_primary_nav` guard, and
    // the main-content skip link is NOT (positional, so a mis-scoped or deleted
    // guard is caught).
    $guardOpen = strpos($layout, '{{ unless $hide_primary_nav }}');
    /** @var int<0, max> $primarySkip */
    $primarySkip = strpos($layout, 'href="#genesis-nav-primary"');
    $guardClose = $guardOpen === false ? false : strpos($layout, '{{ /unless }}', $guardOpen);
    /** @var int<0, max> $mainSkip */
    $mainSkip = strpos($layout, 'href="#genesis-content"');

    expect($guardOpen)->not->toBeFalse()
        ->and($primarySkip)->not->toBeFalse()
        ->and($guardClose)->not->toBeFalse()
        ->and($guardOpen)->toBeLessThan($primarySkip)      // guard opens before the primary skip link
        ->and($guardClose)->toBeGreaterThan($primarySkip)  // ...and closes after it
        ->and($guardClose)->toBeLessThan($mainSkip);       // ...but before the main skip link
});

it('always renders the resource bar, and guards the primary nav, in real _header.antlers.html', function (): void {
    /** @var string $header */
    $header = file_get_contents(landingNavView('layout/header/_header.antlers.html'));

    // The resource bar always renders, and both flags are passed into the partial so it
    // can gate its links and the hamburger independently.
    expect($header)
        ->not->toContain('$hide_resource_nav && $hide_primary_nav')
        ->toContain(':hide_primary_nav="$hide_primary_nav"')
        ->toContain(':hide_resource_nav="$hide_resource_nav"');

    // Both primary-nav includes (desktop + mobile) are enclosed by one standalone
    // `$hide_primary_nav` guard (distinct from the guards inside the bar).
    $priGuardOpen = strpos($header, '{{ unless $hide_primary_nav }}');
    /** @var int<0, max> $desktop */
    $desktop = strpos($header, 'partial:layout/navigation/main/desktop');
    /** @var int<0, max> $mobile */
    $mobile = strpos($header, 'partial:layout/navigation/main/mobile');
    $priGuardClose = $priGuardOpen === false ? false : strpos($header, '{{ /unless }}', $priGuardOpen);

    $breadcrumbs = strpos($header, 'partial:layout/breadcrumbs/breadcrumbs');

    if ($priGuardOpen === false || $priGuardClose === false) {
        throw new RuntimeException('The primary-nav guard is missing.');
    }

    expect($breadcrumbs)->toBeGreaterThan($priGuardOpen)
        ->and($breadcrumbs)->toBeLessThan($priGuardClose)
        ->and($priGuardOpen)->toBeLessThan($desktop)
        ->and($priGuardClose)->toBeGreaterThan($mobile)   // both includes fall inside the guard
        ->and($desktop)->toBeLessThan($mobile);
});

it('gates the resource links on hide_resource_nav and the hamburger on hide_primary_nav in real _resource-nav.antlers.html', function (): void {
    $src = (string) file_get_contents(landingNavView('layout/header/navbar/_resource-nav.antlers.html'));

    // The text links and the icon links each have a guard, and search follows the second
    // one, outside both. The hamburger has its own later guard.
    $parts = [
        '{{ unless hide_resource_nav }}', 'id="nav-secondary"', '{{ /unless }}',
        'id="nav-resource"', '{{ unless hide_resource_nav }}', 'global_header_resource_navigation_icon', '{{ /unless }}',
        'href="{{ aether_search:path }}"',
        '{{ unless hide_primary_nav }}', 'data-mobile-nav-toggler', '{{ /unless }}',
    ];

    $offset = 0;

    foreach ($parts as $part) {
        $found = strpos($src, $part, $offset);
        expect($found)->not->toBeFalse("expected {$part} in this order");
        $offset = (int) $found + strlen($part);
    }

    expect(substr_count($src, '{{ unless '))->toBe(3);
});

it('adds both toggle fields, defaulting off, inside the marketing-landing header group', function (): void {
    $fieldset = YAML::parse(file_get_contents(
        __DIR__.'/../../../resources/fieldsets/uamsweb_header_selector_landing.yaml'
    ));

    // Locate the marketing-landing header-options group.
    /** @var array<int, array<string, mixed>> $fieldsetFields */
    $fieldsetFields = $fieldset['fields'];

    /** @var array{field: array{if_any: array<string, string>, fields: array<int, array<string, mixed>>}} $group */
    $group = collect($fieldsetFields)
        ->firstWhere('handle', 'header_marketing_landing_page');

    // The group shows on the marketing-landing header style, and on any other while either
    // switch is on, so a stored value is never hidden (UAMS-Web/uams-statamic#2866, #3020).
    expect($group)->not->toBeNull()
        ->and($group['field']['if_any'])->toBe([
            'title_options' => 'equals marketing-landing-page',
            '$root.header_marketing_landing_page.hide_primary_nav' => 'equals true',
            '$root.header_marketing_landing_page.hide_resource_nav' => 'equals true',
        ]);

    // Both toggle fields live in that group, are toggles, and default off.
    $groupFields = collect($group['field']['fields']);

    foreach (['hide_primary_nav', 'hide_resource_nav'] as $handle) {
        /** @var array{field: array{type: mixed, default: mixed}} $toggle */
        $toggle = $groupFields->firstWhere('handle', $handle);

        expect($toggle)->not->toBeNull("expected {$handle} in the marketing-landing group")
            ->and($toggle['field']['type'])->toBe('toggle')
            ->and($toggle['field']['default'])->toBeFalse();
    }
});

it('asks for every other landing field on the marketing-landing title option only', function (): void {
    $group = Fieldset::find('uamsweb_header_selector_landing')?->field('header_marketing_landing_page')
        ?? throw new RuntimeException('The landing header group is missing.');

    /** @var array<int, array<string, mixed>> $configs */
    $configs = $group->config()['fields'];
    $conditions = new Fields($configs)->all()->whereInstanceOf(Field::class)->map(fn (Field $field): mixed => $field->get('if'));

    $landingOnly = ['$root.title_options' => 'equals marketing-landing-page'];

    expect($conditions->all())->toBe([
        'heading' => $landingOnly,
        'body' => $landingOnly,
        'image' => $landingOnly,
        'image_mobile' => $landingOnly,
        'display_media_credit' => $landingOnly,
        'hide_primary_nav' => null,
        'hide_resource_nav' => null,
    ]);
});
