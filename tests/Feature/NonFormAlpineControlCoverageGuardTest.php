<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The sibling of PublicFormControlCoverageGuardTest, for the NON-form Alpine
 * surfaces (UAMS-Web/uams-statamic-archive#2064). That guard is scoped to the public-form view tree by
 * construction; this one covers everything else and the repo as a whole.
 *
 * Why a guard at all: UAMS-Web/uams-statamic-archive#2056 and UAMS-Web/uams-statamic-archive#2060 both shipped a control whose markup was
 * present and whose handler never fired, and in both cases the only assertions
 * were on the markup string. A presence assertion cannot fail when a control
 * stops working, so the coverage that matters is behavioral and something has
 * to insist it exists.
 *
 * @command  php artisan test --compact tests/Feature/NonFormAlpineControlCoverageGuardTest.php
 */

/** The browser suite that must exercise each non-form control's behavior. */
const NON_FORM_CONTROL_SUITE = 'tests/Browser/NonFormAlpineControlsTest.php';

/**
 * The Alpine components rendered outside the public-form view tree, mapped to
 * EVERY view that declares each one. Adding a component here without exercising
 * it in the browser suite fails the coverage check below.
 *
 * The value is a list rather than a single path because a component is not
 * declared once (UAMS-Web/uams-statamic-archive#2281). `fadFilter` had five declarations across three views,
 * three of them in one file, with three different argument shapes, and a
 * `component => view` map could express none of that, so four of the five sat
 * outside this guard while it reported them covered.
 *
 * @return array<string, list<string>>
 */
function nonFormAlpineSurfaces(): array
{
    return [
        'galleryLightbox' => ['vendor/uams-web/aether-page-builder/resources/views/sets/_gallery.antlers.html'],
        'liteVideo' => ['vendor/uams-web/aether-media-embeds/resources/views/sets/_video.antlers.html'],
        'fadFilter' => [
            'vendor/uams-web/aether-clinical/resources/views/clinical_expertise/_related.antlers.html',
            'vendor/uams-web/aether-clinical/resources/views/clinical_expertise/section.antlers.html',
            'vendor/uams-web/aether-clinical/resources/views/page_builder/_uamsweb_block_fad_locations.antlers.html',
            'vendor/uams-web/aether-clinical/resources/views/page_builder/_uamsweb_block_fad_providers.antlers.html',
            'vendor/uams-web/aether-clinical/resources/views/page_builder/components/_fad_clinical_resource_list.antlers.html',
        ],
        'calculator' => ['vendor/uams-web/aether-page-builder/resources/views/sets/_calculator.antlers.html'],
        'siteSearchTypeahead' => ['vendor/uams-web/aether-search/resources/views/index.antlers.html'],
        // Registered by the add-on's own nonce-carrying inline script, not this site's bundle (#2187)
        'fadTablePager' => [
            'vendor/uams-web/aether-clinical/resources/views/page_builder/components/_fad_location_table.antlers.html',
            'vendor/uams-web/aether-clinical/resources/views/page_builder/components/_fad_provider_table.antlers.html',
        ],
    ];
}

/**
 * Alpine components a served view declares that the browser suite does not exercise yet, each
 * mapped to the ticket that adds the exercise. A component listed here is exempt from the map
 * above and from the browser-suite check, and from nothing else: the check below still fails
 * when it stops being declared, so the list cannot outlive the component.
 *
 * @return array<string, string> Component => the ticket that moves it into the map.
 */
function nonFormAlpineSurfacesAwaitingCoverage(): array
{
    return [];
}

/**
 * The names of the Alpine components `$source` declares by name, ignoring any Antlers comment.
 *
 * Only a named component counts: `x-data="fadFilter"`, `x-data="fadFilter([...])"` and the same
 * in single quotes. An inline object literal (`x-data="{ ... }"`) names nothing, and the last
 * test in this file forbids it anyway.
 *
 * @return list<string> Sorted, without duplicates.
 */
function alpineComponentsDeclaredIn(string $source): array
{
    $withoutComments = preg_replace('/\{\{#.*?#\}\}/s', '', $source) ?? $source;

    preg_match_all('/x-data\s*=\s*["\']\s*([A-Za-z_$][A-Za-z0-9_$]*)/', $withoutComments, $matches);

    $names = array_values(array_unique($matches[1]));
    sort($names);

    return $names;
}

/**
 * Whether `$source` declares `$component`, ignoring any Antlers comment.
 *
 * A declaration quoted in prose is not a declaration.
 * `page_builder/components/_block_fad_filter.antlers.html` describes the block it
 * belongs to inside a `{{# @desc … #}}` header and names `x-data="fadFilter"`
 * doing so; the survey that first counted these read it as a fourth declaring
 * view (UAMS-Web/uams-statamic-archive#2281). A scan that counts prose reports a view rendering no component.
 */
function alpineComponentIsDeclaredIn(string $source, string $component): bool
{
    $withoutComments = preg_replace('/\{\{#.*?#\}\}/s', '', $source) ?? $source;

    return str_contains($withoutComments, 'x-data="'.$component);
}

/**
 * Every view this application serves: its own, the search add-on's, the people
 * add-on's (#696), the page-builder add-on's (#1615), the media embeds add-on's
 * (#2402), the map embeds add-on's (#2337), the posts add-on's (#1617), the pages
 * add-on's (#1623) and the clinical add-on's (#1612).
 *
 * @return list<SplFileInfo>
 */
function viewsServedByThisApplication(): array
{
    return array_values([
        ...File::allFiles(base_path('resources/views')),
        ...File::allFiles(base_path('vendor/uams-web/aether-search/resources/views')),
        ...File::allFiles(base_path('vendor/uams-web/aether-people/resources/views')),
        ...File::allFiles(base_path('vendor/uams-web/aether-page-builder/resources/views')),
        ...File::allFiles(base_path('vendor/uams-web/aether-media-embeds/resources/views')),
        ...File::allFiles(base_path('vendor/uams-web/aether-map-embeds/resources/views')),
        ...File::allFiles(base_path('vendor/uams-web/aether-posts/resources/views')),
        ...File::allFiles(base_path('vendor/uams-web/aether-pages/resources/views')),
        ...File::allFiles(base_path('vendor/uams-web/aether-clinical/resources/views')),
    ]);
}

/**
 * Every view that declares `$component`, sorted: this application's, and the search
 * add-on's, whose page declares `siteSearchTypeahead`.
 *
 * @return list<string>
 */
function viewsDeclaringAlpineComponent(string $component): array
{
    $found = [];

    foreach (viewsServedByThisApplication() as $file) {
        /** @var SplFileInfo $file */
        if (! alpineComponentIsDeclaredIn($file->getContents(), $component)) {
            continue;
        }

        // Normalized to forward slashes: `allFiles()` yields mixed separators on
        // Windows, so a platform-shaped literal would pass on one OS only.
        $found[] = str_replace(
            DIRECTORY_SEPARATOR,
            '/',
            str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname())
        );
    }

    sort($found);

    return $found;
}

it('has surfaces to guard, and each declares its component where this guard says it does', function (): void {
    // A guard over an empty or drifted set is not a guard. If a view moves, this
    // fails first and names it, rather than the checks below passing vacuously.
    expect(nonFormAlpineSurfaces())->not->toBeEmpty();

    foreach (nonFormAlpineSurfaces() as $component => $views) {
        expect($views)->not->toBeEmpty();

        foreach ($views as $view) {
            $path = base_path($view);

            // A message argument is deliberately absent: Pest reads a second argument to
            // `toContain()` as another NEEDLE, so passing prose there asserts the prose is
            // in the file and fails for the wrong reason.
            expect(File::exists($path))->toBeTrue();
            expect(File::get($path))->toContain('x-data="'.$component);
        }
    }
});

it('detects a real declaration and ignores one quoted inside an Antlers comment', function (): void {
    // ---
    // The PERFORMED control for the check below, which reports which views declare
    // a component. A short or empty result there is indistinguishable from a
    // scanner that cannot see, so the scanner is exercised on both arms first,
    // against source it is known to be right about.
    //
    // UAMS-Web/uams-statamic-archive#2064's own coverage check called its negative control "structural rather
    // than performed". That is the shape that let UAMS-Web/uams-statamic-archive#2281's defects through, so this
    // one is performed.
    // ---
    expect(alpineComponentIsDeclaredIn('<div x-data="fadFilter">', 'fadFilter'))->toBeTrue();
    expect(alpineComponentIsDeclaredIn('<div x-data="fadFilter([\'type\'])">', 'fadFilter'))->toBeTrue();

    expect(alpineComponentIsDeclaredIn('{{# wrapped in x-data="fadFilter" #}}', 'fadFilter'))->toBeFalse();
    expect(alpineComponentIsDeclaredIn('<div x-data="somethingElse">', 'fadFilter'))->toBeFalse();
});

it('lists every view declaring a guarded component, and no view that does not', function (): void {
    // ---
    // Defect 1 of UAMS-Web/uams-statamic-archive#2281. The map held ONE view per component, so four of
    // `fadFilter`'s five declarations sat outside this guard and adding a fifth
    // would have failed nothing. This compares the mapped set against the tree.
    //
    // It fails in both directions deliberately — a declaration in an unlisted
    // view, and a listed view that stopped declaring it — because a map that
    // drifts silently is precisely what is being fixed.
    // ---
    foreach (nonFormAlpineSurfaces() as $component => $views) {
        $expected = $views;
        sort($expected);

        expect(viewsDeclaringAlpineComponent($component))->toBe($expected);
    }
});

it('reads the names of the components a view declares, and none from a comment or a literal', function (): void {
    // ---
    // The PERFORMED control for the check below. A scanner that cannot see returns
    // an empty list, which would read as a tree declaring nothing unmapped.
    // ---
    expect(alpineComponentsDeclaredIn(implode("\n", [
        '<div x-data="fadTablePager" data-per-page="12">',
        "<div x-data=\"fadFilter(['specialty'], 'provider')\">",
        "<div x-data='liteVideo'>",
        '<div x-data="fadFilter">',
        '{{# describes x-data="galleryLightbox" in prose #}}',
        '<div x-data="{ open: false }">',
    ])))->toBe(['fadFilter', 'fadTablePager', 'liteVideo']);

    expect(alpineComponentsDeclaredIn('<div class="plain"></div>'))->toBe([]);
});

it('names every Alpine component a served view declares, in the map or awaiting coverage', function (): void {
    // ---
    // The map above is checked only for the components it already names, so a
    // component that arrives with an add-on release passed this guard unnoticed:
    // `fadTablePager` came with aether-clinical v0.14.0 that way (#2187). This
    // compares every named component the served views declare against the map plus
    // the awaiting-coverage list, in both directions.
    // ---
    $declared = [];

    foreach (viewsServedByThisApplication() as $file) {
        /** @var SplFileInfo $file */
        $declared = [...$declared, ...alpineComponentsDeclaredIn($file->getContents())];
    }

    $declared = array_values(array_unique($declared));
    sort($declared);

    $named = [...array_keys(nonFormAlpineSurfaces()), ...array_keys(nonFormAlpineSurfacesAwaitingCoverage())];
    sort($named);

    expect($declared)->toBe($named);
});

it('keeps a component out of the map while it awaits coverage', function (): void {
    expect(array_intersect(
        array_keys(nonFormAlpineSurfaces()),
        array_keys(nonFormAlpineSurfacesAwaitingCoverage())
    ))->toBe([]);
});

it('exercises every non-form Alpine component in the browser suite', function (): void {
    $suite = base_path(NON_FORM_CONTROL_SUITE);

    expect(File::exists($suite))->toBeTrue();

    $source = File::get($suite);

    // ---
    // The negative control is structural rather than performed: the expectation
    // reads the surface map, so dropping a component from the browser suite makes
    // this fail by construction. Verified by deleting the `liteVideo` arm locally,
    // which reds this test naming that component, and restoring it.
    // ---
    foreach (array_keys(nonFormAlpineSurfaces()) as $component) {
        expect($source)->toContain($component);
    }
});

it('declares no inline x-data object literal anywhere in the view tree', function (): void {
    // ---
    // The UAMS-Web/uams-statamic-archive#2060 defect, asserted repo-wide rather than for the form tree alone.
    // `x-data='{ items: [], add() {...} }'` is a CSP PARSE ERROR: the component
    // never exists, so the field rendered no inputs at all and submitted nothing.
    // The form guard covers its own directory; this covers everywhere else, so a
    // new surface cannot reintroduce it outside that tree.
    // ---
    $offenders = [];

    foreach (viewsServedByThisApplication() as $file) {
        /** @var SplFileInfo $file */
        // A literal of plain values parses under the CSP build (3.15 and later); one with a
        // method does not. The list layout's filter toggle is the one literal allowed, spelled
        // out so that any change to it is looked at again (UAMS-Web/uams-statamic#2777).
        $source = str_replace('x-data="{ filtersOpen: false }"', '', $file->getContents());

        if (preg_match('/x-data\s*=\s*([\'"])\s*\{/', $source) === 1) {
            // Normalized to forward slashes: `allFiles()` yields mixed separators on
            // Windows, so a platform-shaped literal below would pass on one OS only.
            $offenders[] = str_replace(
                DIRECTORY_SEPARATOR,
                '/',
                str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname())
            );
        }
    }

    // ---
    // INVERTED from UAMS-Web/uams-statamic-archive#2064's characterization, which pinned
    // `_calculator.antlers.html` as the one remaining offender. UAMS-Web/uams-statamic-archive#2247 converted
    // it to the registered `calculator` component, so the expected list is now
    // empty and this guards the whole view tree rather than pinning a known gap.
    //
    // Why UAMS-Web/uams-statamic-archive#2060's sweep reported zero while this file existed: it predates that
    // sweep by nearly three months (added 2026-05-27, swept 2026-08-19), so the
    // file was there to be found. UAMS-Web/uams-statamic-archive#2060's own offender was single-quoted --
    // `x-data='{` on the Lists fieldtype -- and the calculator is double-quoted,
    // so a pattern written from the defect in hand would not have matched it.
    // The regex above is quote-agnostic for exactly that reason.
    // ---
    expect($offenders)->toBe([]);
});
