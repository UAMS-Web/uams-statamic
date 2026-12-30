<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Pest\Browser\Api\ArrayablePendingAwaitablePage;
use Pest\Browser\Api\PendingAwaitablePage;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Entry;

/*
 | Behavioral coverage for the NON-form Alpine controls (UAMS-Web/uams-statamic-archive#2064), the follow-up to
 | UAMS-Web/uams-statamic-archive#2060 which fixed this class on public forms only.
 |
 | What these add, and it is narrower than "test the components": the component
 | LOGIC is already covered in jsdom by resources/js/{gallery-lightbox,fad-filter}.test.js
 | and, for lite-video, by uams-web/aether-media-embeds. What no test reaches is the
 | BINDING — whether the CSP build actually wires `@click="show($el)"` on a real page to the registered component.
 |
 | That is the gap UAMS-Web/uams-statamic-archive#2056 fell through: the replicator's `addSet('<type>')` was a
 | correct expression the CSP parser rejected, producing NO console error and no
 | visual difference, so a jsdom unit test and a markup-presence assertion both
 | passed while the control did nothing.
 |
 | So each test here clicks the real control rendered from the real partial, then
 | reads the component's own state. The pre-existing presence assertions in
 | GallerySetTest / LiteVideoFacadeTest / FadProvidersBlockTest stay: they pin the
 | markup SHAPE, and these pin that the shape binds. Neither is sufficient alone.
 |
 | @command vendor/bin/pest tests/Browser/NonFormAlpineControlsTest.php
 */

/** The fixture's public path, fixed so afterEach can delete it. */
function nonFormControlsFixturePath(): string
{
    return public_path('__non_form_alpine_controls_fixture.html');
}

/**
 * Write a fixture page carrying the given rendered markup plus the built site
 * bundle, and return its public path.
 */
function writeNonFormControlsFixture(string $bodyHtml): string
{
    /** @var array<string, array{file?: string}> $manifest */
    $manifest = json_decode(File::get(public_path('build/manifest.json')), true);
    $siteJs = '/build/'.($manifest['resources/js/site.js']['file'] ?? '');

    $fixture = nonFormControlsFixturePath();

    File::put($fixture, implode('', [
        '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">',
        '<title>Non-form Alpine controls fixture</title>',
        '<script defer src="/vendor/statamic/frontend/js/helpers.js"></script><script defer src="/vendor/aether-alpine-csp-forms/frontend/alpine-csp.js"></script><script type="module" src="'.$siteJs.'"></script>',
        '</head><body><h1>Non-form Alpine controls fixture</h1>',
        $bodyHtml,
        '</body></html>',
    ]));

    return $fixture;
}

/**
 * Render one of the repo's real partials, so the markup under test is the shipped markup.
 *
 * @param  array<string, mixed>  $data
 */
function renderPartial(string $relativeView, array $data): string
{
    // The set partials are served by add-ons, so read the copy the site serves
    return (string) Antlers::parse(File::get(servedResourcePath('views/'.$relativeView)), $data);
}

/** Read a JSON blob of component state from the page. */
function readComponentState(
    ArrayablePendingAwaitablePage|PendingAwaitablePage $page,
    string $selector,
    string $expression
): string {
    return mustBeString($page->script(
        '(() => { const el = document.querySelector('.json_encode($selector).');'
        .' if (!el) { return "no-element"; }'
        .' const d = window.Alpine.$data(el);'
        .' if (!d) { return "no-component"; }'
        .' return String('.$expression.'); })()'
    ), 'the component state');
}

afterEach(function (): void {
    if (File::exists($fixture = nonFormControlsFixturePath())) {
        File::delete($fixture);
    }
});

it('opens the gallery lightbox at the clicked image', function (): void {
    $markup = renderPartial('sets/_gallery.antlers.html', [
        'images' => [
            ['url' => '/img/one.jpg', 'alt' => 'Nyota Uhura', 'caption' => 'First'],
            ['url' => '/img/two.jpg', 'alt' => 'Montgomery Scott', 'caption' => 'Second'],
            ['url' => '/img/three.jpg', 'alt' => 'Hikaru Sulu', 'caption' => 'Third'],
        ],
    ]);

    // The partial must actually have rendered its triggers, or the clicks below
    // would pass vacuously against an empty page.
    expect($markup)->toContain('x-data="galleryLightbox"')
        ->toContain('data-gallery-item');

    writeNonFormControlsFixture($markup);
    $page = visit('/__non_form_alpine_controls_fixture.html');

    $state = fn (string $expr): string => readComponentState($page, '[x-data="galleryLightbox"]', $expr);

    // Closed on load, and the component collected the three triggers.
    expect($state('d.open'))->toBe('false');
    expect($state('d.images.length'))->toBe('3');

    // ---
    // REGRESSION GUARD for UAMS-Web/uams-statamic-archive#2246, which this test previously pinned as a defect.
    //
    // Clicking a trigger must open the lightbox at that image. It did not, and the
    // cause was NOT the handler binding and NOT the `$el` argument — both work.
    // `show()` was called, with the correct button. It returned early.
    //
    // Under `@alpinejs/csp` a method invoked from a directive expression sees `$el`
    // as the element carrying that directive. `triggers()` queried
    // `this.$el.querySelectorAll(...)`, so from a `@click` on a button it searched
    // INSIDE THE BUTTON, found no `[data-gallery-item]`, and `indexOf(trigger)`
    // returned `-1` — the silent guard at the top of `show()`. The fix is `$root`.
    //
    // Measured inside the invoked method, before the fix:
    //     show called · arg = the clicked button · images 2
    //     $el === component root  FALSE      triggers().length  0      indexOf  -1
    // and from OUTSIDE the component at the same moment:
    //     $el === component root  TRUE       triggers().length  2      indexOf  0
    //
    // That second row is why the defect survived so long: every probe that reads
    // the component from outside sees a healthy component, because there `$el` IS
    // the root. Only a reading taken INSIDE the call shows it.
    //
    // `next()` was unaffected throughout and is asserted below as the control — not
    // because its argument shape differs, but because it never touches `$el`.
    // ---
    $page->script('(() => { const t = document.querySelectorAll("[data-gallery-item]");'
        .' if (t[1]) { t[1].click(); } return 1; })()');

    expect($state('d.open'))->toBe('true');
    expect($state('d.current'))->toBe('1');

    // The direct call keeps working, which separates a dead BINDING from a broken
    // COMPONENT if this ever regresses: if the click arm above fails while this
    // passes, the handler is the suspect; if both fail, the component is.
    $page->script('(() => { const root = document.querySelector(\'[x-data="galleryLightbox"]\');'
        .' const d = window.Alpine.$data(root);'
        .' const t = root.querySelectorAll("[data-gallery-item]");'
        .' d.show(t[2]); return 1; })()');

    expect($state('d.current'))->toBe('2');

    // ---
    // The zero-argument control. `next()` bound throughout, including while the
    // trigger was dead — and the reason is NOT its argument shape. It never reads
    // `$el`, so the `triggers()` fault above could not reach it.
    //
    // An earlier revision of this comment concluded from these same two facts that
    // "the ARGUMENT is the difference" and named the CSP parser's grammar as the
    // cause. That was refuted twice: the parser evaluates `show($el)` correctly in
    // isolation, calling `show` with the button, and instrumenting the live call
    // showed `show` running with the right argument and returning early. Two
    // handlers differing in argument shape AND in `$el` use cannot separate them;
    // the discriminator this block was built on could not do the job asked of it.
    // ---
    $page->script('(() => { const b = document.querySelector(".gallery-lightbox__next");'
        .' if (b) { b.click(); } return 1; })()');

    // The direct call above left `current` at 2, and `next()` wraps 2 -> 0 across the
    // three images. ANY movement proves the handler fired; the specific value pins the
    // wrap. This assertion held while the trigger was broken and holds now, which is
    // what makes it the control rather than a second copy of the arm under test.
    expect($state('d.current'))->toBe('0');
});

it('gives the lite video player a working src on activation', function (): void {
    $markup = renderPartial('sets/_video.antlers.html', [
        'video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'title' => 'Enterprise briefing',
    ]);

    expect($markup)->toContain('x-data="liteVideo"')
        ->toContain('@click="load()"');

    // ---
    // The src is rendered by the partial, not bound by Alpine (UAMS-Web/uams-statamic-archive#2245). Under
    // `@alpinejs/csp` Alpine cannot touch an iframe by ANY route: `evaluator.js`
    // refuses to evaluate an expression ON one, and `parser.js` refuses to let an
    // expression access a value that IS one. That second guard is why replacing
    // `:src` with `$refs.player.src` and then with a DOM query both failed - the
    // route changed and the prohibition did not.
    //
    // So the assertion below is on the ATTRIBUTE, not on a component property. A
    // getter can compute the right url while the element receives nothing, which
    // is exactly the shape this suite exists to catch.
    // ---
    expect($markup)->not->toContain(':src="iframeSrc"')
        ->not->toContain('x-ref="player"');

    writeNonFormControlsFixture($markup);
    $page = visit('/__non_form_alpine_controls_fixture.html');

    $state = fn (string $expr): string => readComponentState($page, '[x-data="liteVideo"]', $expr);

    expect($state('d.loaded'))->toBe('false');

    // Before activation the facade holds: no player element exists at all, which is
    // the point of the facade and is asserted so a regression to an always-present
    // iframe cannot pass here.
    $before = mustBeString($page->script(
        '(() => document.querySelectorAll("[x-data=liteVideo] iframe").length ? "present" : "absent")()'
    ), 'the pre-activation player count');

    expect($before)->toBe('absent');

    $page->script('(() => { const b = document.querySelector("[x-data=liteVideo] button"); if (b) { b.click(); } return 1; })()');

    expect($state('d.loaded'))->toBe('true');

    $srcAttr = mustBeString($page->script(
        '(() => { const f = document.querySelector("[x-data=liteVideo] iframe"); return f ? (f.getAttribute("src") || "(empty)") : "no-iframe"; })()'
    ), 'the iframe src attribute');

    expect($srcAttr)->toBe('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1');

    // Focus moves to the player. `load()` does this with plain DOM work inside a
    // component method rather than an Alpine expression, which is what keeps it
    // clear of the iframe guards above.
    $focused = mustBeString($page->script(
        '(() => { const a = document.activeElement;'
        .' return a ? (a.tagName.toLowerCase() + "." + (a.className || "")) : "none"; })()'
    ), 'the focused element');

    expect($focused)->toContain('iframe');
});

it('binds the find-a-doc filter reset control', function (): void {
    // `reset()` lives in the filter partial, which renders inside the `fadFilter`
    // scope declared by clinical_expertise/section.antlers.html. The wrapper is
    // reproduced here with the argument list that view's FIRST declaration passes
    // (line 45, the provider facets); everything inside it is the shipped partial.
    //
    // The six facets are copied from that line rather than shortened. An earlier
    // version passed two and claimed to pass "the same arguments that view passes"
    // (UAMS-Web/uams-statamic-archive#2281): harmless for `reset()`, and wrong for the class of defect this suite
    // exists to catch, since UAMS-Web/uams-statamic-archive#2064's whole premise is that expression SHAPE can fail
    // under `@alpinejs/csp` while the markup reads correctly. A fixture that does not
    // reproduce the shipped expression cannot rule that out.
    $filter = renderPartial('clinical_expertise/_section_filter.antlers.html', [
        'filter_noun_plural' => 'providers',
        // The search control is gated on `show_search`; a section that omits it
        // renders no search box and the engine is inert without one.
        'show_search' => true,
    ]);

    expect($filter)->toContain('@click="reset()"')
        ->toContain('x-model="search"');

    writeNonFormControlsFixture(
        '<div class="aoe-section-filterable"'
        ." x-data=\"fadFilter(['specialty', 'region', 'expertise', 'patient_types',"
        ." 'gender', 'language'], 'provider', 'providers')\">"
        .$filter
        .'</div>'
    );

    $page = visit('/__non_form_alpine_controls_fixture.html');

    $state = fn (string $expr): string => readComponentState($page, '.aoe-section-filterable', $expr);

    // Type into the search box so reset has something to clear.
    $page->script('(() => { const s = document.querySelector("[data-fad-search]");'
        .' if (s) { s.value = "Uhura";'
        .'   s.dispatchEvent(new Event("input", { bubbles: true })); } return 1; })()');

    expect($state('d.search'))->toBe('Uhura');

    $page->script('(() => { const b = Array.from(document.querySelectorAll("input[type=button]"))'
        .'.find(x => /reset/i.test(x.value));'
        .' if (b) { b.click(); } return 1; })()');

    expect($state('d.search'))->toBe('');

    assertNoAppJavaScriptErrors($page);
});

it('binds the find-a-doc filter reset control when fadFilter is declared bare', function (): void {
    // ---
    // Defect 2 of UAMS-Web/uams-statamic-archive#2281: `_uamsweb_block_fad_providers.antlers.html:73` declares
    // `<div x-data="fadFilter" data-fad-namespace="…">` — the component named with
    // NO invocation and no arguments. UAMS-Web/uams-statamic-archive#2064 listed that surface and nothing
    // exercised it, so the only covered shape was `fadFilter(...)`.
    //
    // The bare form is supported rather than suspect: `resources/js/fad-filter.js`
    // documents it as "the single-block default and what a bare
    // `<div x-data="fadFilter">` (no `data-fad-namespace`) produces". This asserts
    // that, so a change making the arguments mandatory fails here instead of
    // silently disabling every providers block.
    // ---
    $filter = renderPartial('clinical_expertise/_section_filter.antlers.html', [
        'filter_noun_plural' => 'providers',
        'show_search' => true,
    ]);

    writeNonFormControlsFixture(
        '<div class="aoe-section-filterable" x-data="fadFilter">'.$filter.'</div>'
    );

    $page = visit('/__non_form_alpine_controls_fixture.html');

    $state = fn (string $expr): string => readComponentState($page, '.aoe-section-filterable', $expr);

    $page->script('(() => { const s = document.querySelector("[data-fad-search]");'
        .' if (s) { s.value = "Chekov";'
        .'   s.dispatchEvent(new Event("input", { bubbles: true })); } return 1; })()');

    // Reaching component state at all proves the bare declaration produced a
    // component; one that was never invoked, and that Alpine could not resolve,
    // would leave nothing to read here.
    expect($state('d.search'))->toBe('Chekov');

    $page->script('(() => { const b = Array.from(document.querySelectorAll("input[type=button]"))'
        .'.find(x => /reset/i.test(x.value));'
        .' if (b) { b.click(); } return 1; })()');

    expect($state('d.search'))->toBe('');

    assertNoAppJavaScriptErrors($page);
});

it('binds each calculator variable handle to the calculator component itself', function (): void {
    // The shipped set, rendered with a two-variable calculator where one variable
    // splits. `calculator_entry` is the picked-entry loop the set opens with, so
    // the data below stands in for a published Calculator entry.
    //
    // Before UAMS-Web/uams-statamic-archive#2247 this markup carried an inline `x-data` object literal, which is
    // a CSP parse error -- so no component existed and `readComponentState` below
    // would return "no-component" rather than a value.
    $markup = renderPartial('sets/_calculator.antlers.html', [
        'calculator_entry' => [[
            'id' => 'calc-1',
            'published' => true,
            'parts' => [
                ['handle' => 'alpha', 'split' => [], 'last' => false],
                ['handle' => 'beta', 'split' => [['handle' => 'beta_low'], ['handle' => 'beta_high']], 'last' => true],
            ],
        ]],
    ]);

    // The seeded factory call, not an object literal. Asserted here because the
    // rest of this test is meaningless if the set stopped rendering the component.
    expect($markup)->toContain('x-data="calculator([');

    // The seed the set emits for this entry, asserted rather than assumed, so the
    // probe below cannot drift from the shipped interpolation.
    expect($markup)->toContain("x-data=\"calculator(['alpha', 'beta', 'beta_low', 'beta_high'])\"");

    // `partials/calculator` needs a full Calculator entry to render its inputs, so
    // the probe supplies two `x-model` inputs directly. The component and its seed
    // are the shipped ones; only the inputs are stand-ins.
    // Only the probe goes into the fixture. The rendered set is asserted above but
    // NOT written: it contains `{{ partial:partials/calculator }}`, which
    // `Antlers::parse` over raw file contents does not resolve, so writing it
    // would put unresolved markup ahead of the probe.
    writeNonFormControlsFixture(
        "<div id=\"probe\" x-data=\"calculator(['alpha', 'beta', 'beta_low', 'beta_high'])\" data-calculator-context>"
        .'<input data-probe-alpha x-model="alpha">'
        .'<input data-probe-beta-low x-model="beta_low">'
        .'</div>'
    );

    $page = visit('/__non_form_alpine_controls_fixture.html');

    $state = fn (string $expr): string => readComponentState($page, '#probe', $expr);

    // Every handle, including each split sub-handle, resolves on this component's
    // scope and starts empty.
    //
    // `in` rather than `Object.hasOwn`: Alpine's `$data()` hands back a scope
    // built on a prototype chain, so a property the factory declared is reachable
    // without being an OWN property of the returned object. `hasOwn` reads
    // `false` here even when the seeding worked, which is a fact about Alpine's
    // scope construction rather than about the component.
    expect($state('"alpha" in d'))->toBe('true')
        ->and($state('"beta" in d'))->toBe('true')
        ->and($state('"beta_low" in d'))->toBe('true')
        ->and($state('"beta_high" in d'))->toBe('true')
        ->and($state('d.alpha'))->toBe('')
        ->and($state('d.beta_high'))->toBe('');

    // Typing reaches this component's own state rather than an ancestor's.
    $page->script('(() => { const i = document.querySelector("[data-probe-alpha]");'
        .' i.value = "42"; i.dispatchEvent(new Event("input", { bubbles: true })); return 1; })()');

    expect($state('d.alpha'))->toBe('42');

    $page->script('(() => { const i = document.querySelector("[data-probe-beta-low]");'
        .' i.value = "7"; i.dispatchEvent(new Event("input", { bubbles: true })); return 1; })()');

    expect($state('d.beta_low'))->toBe('7')
        ->and($state('d.alpha'))->toBe('42');

    assertNoAppJavaScriptErrors($page);
});

it('tells a screen reader the answer of a calculator once typing has paused', function (): void {
    $entry = (new StatamicEntry)->set('parts', [
        ['id' => 'row-pounds', 'handle' => 'pounds', 'label' => 'Pounds', 'kind' => 'input', 'unit' => 'lb'],
        [
            'id' => 'row-half',
            'handle' => 'half',
            'label' => 'Half',
            'kind' => 'output',
            'unit' => 'lb',
            'formula' => 'pounds * 0.5',
            'decimals' => 1,
        ],
    ]);

    Entry::shouldReceive('find')->with('kirk')->andReturn($entry);

    $calculator = (string) Antlers::parse('{{ partial:partials/calculator }}', ['id' => 'kirk'], true);

    writeNonFormControlsFixture(
        "<div id=\"probe\" x-data=\"calculator(['pounds', 'half'])\" data-calculator-context>{$calculator}</div>"
    );

    $page = visit('/__non_form_alpine_controls_fixture.html');

    $status = fn (): string => mustBeString(
        $page->script('document.querySelector("[data-calculator-status]").textContent'),
        'the calculator status'
    );

    expect(readComponentState($page, '#probe', 'd.pounds'))->toBe('');

    // The engines arrive after the component has started (#2573)
    $bound = fn (): bool => $page->script(
        'document.querySelector("[data-calculator-status]").dataset.calculatorStatusBound === "1"'
    ) === true;

    for ($waited = 0.0; $waited <= 10.0 && ! $bound(); $waited += 0.2) {
        $page->wait(0.2);
    }

    expect($bound())->toBeTrue()
        ->and($status())->toBe('');

    $page->script('(() => { const i = document.querySelector("#calculator-kirk-pounds");'
        .' i.value = "10"; i.dispatchEvent(new Event("input", { bubbles: true })); return 1; })()');

    for ($waited = 0.0; $waited <= 10.0 && $status() === ''; $waited += 0.2) {
        $page->wait(0.2);
    }

    expect($status())->toBe('Half: 5.0 lb');

    // A reset empties the answer without announcing anything
    $page->script('(() => { document.querySelector("[data-calculator-reset=local]").click(); return 1; })()');

    expect($status())->toBe('');

    assertNoAppJavaScriptErrors($page);
});

it('pages the find-a-doc provider table, with every row in the HTML first', function (): void {
    // ---
    // `fadTablePager` arrived with aether-clinical v0.14.0 (#2187). Unlike the components
    // above it is registered by the add-on's own nonce-carrying inline script, not by this
    // site's bundle, so what is under test is that script registering the component under
    // the CSP build of Alpine and the component binding to the shipped table.
    //
    // Seven rows at three a page make three pages, the last one short, so a page change
    // that showed the wrong slice or miscounted the last page would read differently.
    // ---
    $crew = ['James Kirk', 'Spock', 'Leonard McCoy', 'Montgomery Scott', 'Nyota Uhura', 'Hikaru Sulu', 'Pavel Chekov'];

    $items = array_map(static fn (string $name): array => [
        'url' => '/providers/'.str_replace(' ', '-', strtolower($name)),
        'display_name_full_with_clinical_credentials' => ['text' => $name],
        'clinical_title' => 'Officer',
    ], $crew);

    $views = base_path('vendor/uams-web/aether-clinical/resources/views/page_builder/components/');

    $table = (string) Antlers::parse(File::get($views.'_fad_provider_table.antlers.html'), [
        'fad_table_items' => $items,
        'fad_table_caption' => 'Enterprise crew',
        'fad_table_paginate' => true,
        'fad_table_per_page' => 3,
        'fad_table_namespace' => 'enterprise-crew',
    ]);

    // The registration script is also rendered from its own partial, so the fixture carries
    // it whether or not `Antlers::parse` over raw file contents resolves the table's
    // `{{ partial:... }}` tag. A second copy registers nothing twice: the script checks a
    // flag first.
    $script = (string) Antlers::parse(File::get($views.'_fad_table_pager_script.antlers.html'), []);

    expect($table)->toContain('x-data="fadTablePager"')
        ->toContain('data-per-page="3"')
        ->and($script)->toContain("Alpine.data('fadTablePager'");

    // ---
    // Every row is in the HTML before the script runs, none of them hidden, and the
    // controls' `nav` starts hidden. This is the markup the fixture serves, so it is what
    // a crawler or a reader with no scripting receives.
    // ---
    // Rows are counted as `tr` tags, because the table may carry the script, whose
    // `tr[data-fad-row]` selector would add one to a count of the bare attribute.
    expect(preg_match_all('/<tr\b[^>]*\bdata-fad-row\b/', $table))->toBe(7)
        ->and(preg_match('/<tr[^>]*data-fad-row[^>]*hidden/', $table))->toBe(0);

    foreach ($crew as $name) {
        expect($table)->toContain($name);
    }

    expect(preg_match('/<nav[^>]*id="enterprise-crew-pager"[^>]*hidden/', $table))->toBe(1);

    writeNonFormControlsFixture($table.$script);
    $page = visit('/__non_form_alpine_controls_fixture.html');

    $state = fn (string $expr): string => readComponentState($page, '[x-data="fadTablePager"]', $expr);

    // The names of the rows the component is showing, in order.
    $visible = fn (): string => mustBeString($page->script(
        '(() => Array.from(document.querySelectorAll("tr[data-fad-row]"))'
        .'.filter(r => !r.hidden).map(r => r.querySelector("th").textContent.trim()).join("|"))()'
    ), 'the visible rows');

    // The labels of the page buttons carrying `aria-current="page"`.
    $current = fn (): string => mustBeString($page->script(
        '(() => Array.from(document.querySelectorAll("#enterprise-crew-pager [aria-current=page]"))'
        .'.map(b => b.getAttribute("aria-label")).join("|"))()'
    ), 'the current page button');

    $status = fn (): string => mustBeString($page->script(
        '(() => document.querySelector("[data-fad-pager-status]").textContent)()'
    ), 'the status message');

    $click = function (string $label) use ($page): void {
        $page->script('(() => { const b = Array.from(document.querySelectorAll("#enterprise-crew-pager button"))'
            .'.find(x => x.getAttribute("aria-label") === '.json_encode($label).' || x.textContent === '.json_encode($label).');'
            .' if (b) { b.click(); } return 1; })()');
    };

    // The component builds its controls when Alpine starts, which is after the load event
    for ($waited = 0.0; $waited <= 15.0; $waited += 0.2) {
        if ($page->script('(() => !document.querySelector("#enterprise-crew-pager").hidden)()') === true) {
            break;
        }

        $page->wait(0.2);
    }

    // The controls appear: Previous, one button per page, Next
    expect(mustBeString($page->script(
        '(() => Array.from(document.querySelectorAll("#enterprise-crew-pager button")).map(b => b.textContent).join("|"))()'
    ), 'the page controls'))->toBe('Previous|1|2|3|Next');

    expect($state('d.pages'))->toBe('3')
        ->and($state('d.page'))->toBe('1')
        ->and($visible())->toBe('James Kirk|Spock|Leonard McCoy')
        ->and($current())->toBe('Page 1')
        ->and($status())->toBe('');

    // Choosing the last page shows its one row, and the current marker and the status follow
    $click('Page 3');

    expect($state('d.page'))->toBe('3')
        ->and($visible())->toBe('Pavel Chekov')
        ->and($current())->toBe('Page 3')
        ->and($status())->toBe('Showing 7 to 7 of 7');

    // Previous steps back one page
    $click('Previous');

    expect($state('d.page'))->toBe('2')
        ->and($visible())->toBe('Montgomery Scott|Nyota Uhura|Hikaru Sulu')
        ->and($current())->toBe('Page 2')
        ->and($status())->toBe('Showing 4 to 6 of 7');

    assertNoAppJavaScriptErrors($page);
});

it('filters and pages the provider directory, with the shipped listing and filters', function (): void {
    // ---
    // `fadProviderDirectory` is the component the `/providers` directory declares in
    // aether-clinical's `people/provider/_listing.antlers.html` (#2371). The fixture is
    // that view's own directory markup, from its `x-data` root to the end of the
    // directory, with the two things `Antlers::parse` over raw file contents cannot
    // supply put in: the shipped filters partial, rendered, in place of its partial
    // tag, and the shipped provider cards, rendered, in place of the `providers` loop
    // over the `people` collection. Everything else (the count, the empty state, the
    // pager and its `x-for`) is the view's own markup.
    //
    // Fourteen providers at the listing's own page size of 12 make two pages. Three of
    // them are women, so the gender filter, whose options the partial writes out rather
    // than reading from content, narrows the list to one page of three.
    // ---
    $crew = [
        ['Christopher', 'Pike', 'Male'],
        ['James', 'Kirk', 'Male'],
        ['Leonard', 'McCoy', 'Male'],
        ['Montgomery', 'Scott', 'Male'],
        ['Nyota', 'Uhura', 'Female'],
        ['Hikaru', 'Sulu', 'Male'],
        ['Pavel', 'Chekov', 'Male'],
        ['Christine', 'Chapel', 'Female'],
        ['Janice', 'Rand', 'Female'],
        ['John', 'Kyle', 'Male'],
        ['Kevin', 'Riley', 'Male'],
        ['Eddie', 'Leslie', 'Male'],
        ['Lee', 'Kelso', 'Male'],
        ['Gary', 'Mitchell', 'Male'],
    ];

    $clinical = base_path('vendor/uams-web/aether-clinical/resources/views/');

    $card = File::get($clinical.'page_builder/components/_fad_provider_card.antlers.html');

    $cards = implode("\n", array_map(static fn (array $member): string => (string) Antlers::parse($card, [
        'fad_facet' => true,
        'fad_directory' => true,
        'card_class' => 'provider-card',
        'url' => '/provider/'.strtolower($member[1]),
        'profile_url' => '/provider/'.strtolower($member[1]),
        'gender' => $member[2],
        'person_name' => [
            'first_name' => ['text' => $member[0]],
            'last_name' => ['text' => $member[1]],
        ],
        'display_name_full_with_clinical_credentials' => ['text' => $member[0].' '.$member[1]],
    ]), $crew));

    $filters = (string) Antlers::parse(File::get($clinical.'people/provider/_directory_filters.antlers.html'), []);

    // The directory markup, from the component's root to the line before the view's
    // closing `{{ /if }}`
    $listing = File::get($clinical.'people/provider/_listing.antlers.html');
    $start = strpos($listing, '<div x-data="fadProviderDirectory"');
    $end = strrpos($listing, '{{ /if }}');

    if ($start === false || $end === false) {
        throw new RuntimeException('The listing view no longer declares the fadProviderDirectory root or its closing {{ /if }}.');
    }

    expect($start)->toBeLessThan($end);

    $directory = substr($listing, $start, $end - $start);

    expect(substr_count($directory, '{{ partial:people/provider/directory_filters }}'))->toBe(1)
        ->and(preg_match_all('/\{\{ providers \}\}.*?\{\{ \/providers \}\}/s', $directory))->toBe(1);

    // Placeholders keep the rendered partials out of the second parse, which is trusted, as a
    // view is: an untrusted one prints nothing for the tag that names the providers
    $directory = str_replace('{{ partial:people/provider/directory_filters }}', '@@FILTERS@@', $directory);
    $directory = (string) preg_replace('/\{\{ providers \}\}.*?\{\{ \/providers \}\}/s', '@@CARDS@@', $directory);
    $directory = str_replace(
        ['@@FILTERS@@', '@@CARDS@@'],
        [$filters, $cards],
        (string) Antlers::parse($directory, ['total_results' => count($crew)], true)
    );

    expect($directory)->toContain('data-fad-page-size="12"')
        ->and(substr_count($directory, 'data-fad-card'))->toBe(14)
        ->and($directory)->toContain('data-fad-facet="gender"')
        ->toContain('<option value="female">Female</option>')
        ->toContain('x-for="number in pageWindow"');

    writeNonFormControlsFixture($directory);

    $page = visit('/__non_form_alpine_controls_fixture.html');

    $state = fn (string $expr): string => readComponentState($page, '.provider-directory', $expr);

    // The display names of the cards the component is showing, in order
    $visible = fn (): string => mustBeString($page->script(
        '(() => Array.from(document.querySelectorAll("[data-fad-card]"))'
        .'.filter(c => !c.hidden).map(c => c.getAttribute("data-name")).join("|"))()'
    ), 'the visible cards');

    // The page buttons the pager's `x-for` rendered, and the one marked current
    $pageButtons = fn (): string => mustBeString($page->script(
        '(() => Array.from(document.querySelectorAll(".provider-directory-pager button"))'
        .'.map(b => b.textContent.trim() + (b.getAttribute("aria-current") === "page" ? "*" : "")).join("|"))()'
    ), 'the page buttons');

    $pagerShown = fn (): bool => $page->script(
        '(() => getComputedStyle(document.querySelector(".provider-directory-pager")).display !== "none")()'
    ) === true;

    // Alpine starts after the load event, so wait for the pager it reveals
    for ($waited = 0.0; $waited <= 15.0; $waited += 0.2) {
        if ($pagerShown()) {
            break;
        }

        $page->wait(0.2);
    }

    // Page 1: the first twelve cards, two pages, the count reads fourteen
    expect($state('d.visibleCount'))->toBe('14')
        ->and($state('d.totalPages'))->toBe('2')
        ->and($state('d.page'))->toBe('1')
        ->and($pagerShown())->toBeTrue()
        ->and($pageButtons())->toBe('Previous|1*|2|Next')
        ->and($visible())->toBe(
            'christopher pike|james kirk|leonard mccoy|montgomery scott|nyota uhura|hikaru sulu'
            .'|pavel chekov|christine chapel|janice rand|john kyle|kevin riley|eddie leslie'
        );

    // Next shows the last two
    $page->script('(() => { const b = Array.from(document.querySelectorAll(".provider-directory-pager button"))'
        .'.find(x => x.textContent.trim() === "Next"); if (b) { b.focus(); b.click(); } return 1; })()');

    // Next is disabled on the last page, so the focus goes to the current page's button (#2536)
    expect($state('d.page'))->toBe('2')
        ->and($pageButtons())->toBe('Previous|1|2*|Next')
        ->and($visible())->toBe('lee kelso|gary mitchell')
        ->and($state('d.announcement'))->toBe('14 providers, page 2 of 2')
        ->and($page->script('document.activeElement.textContent.trim()'))->toBe('2');

    // Choosing Female narrows the cards to the three women, back on page 1, and the
    // pager goes away with the second page
    $page->script('(() => { const s = document.querySelector("[data-fad-facet=gender]");'
        .' if (s) { s.value = "female"; s.dispatchEvent(new Event("change", { bubbles: true })); } return 1; })()');

    expect($state('d.filters.gender'))->toBe('female')
        ->and($state('d.visibleCount'))->toBe('3')
        ->and($state('d.totalPages'))->toBe('1')
        ->and($state('d.page'))->toBe('1')
        ->and($visible())->toBe('nyota uhura|christine chapel|janice rand');

    // Alpine hides an `x-show` element after the state that drives it has changed, so
    // give the pager the same bounded wait its appearance had
    for ($waited = 0.0; $waited <= 5.0 && $pagerShown(); $waited += 0.2) {
        $page->wait(0.2);
    }

    // Report what is showing it, should it still show: the inline style Alpine sets, the
    // computed display, and the component's own view of the page count
    expect($pagerShown() ? mustBeString($page->script(
        '(() => { const n = document.querySelector(".provider-directory-pager");'
        .' return "style=" + n.getAttribute("style") + " display=" + getComputedStyle(n).display'
        .' + " isShown=" + n._x_isShown + " totalPages=" + window.Alpine.$data(n).totalPages; })()'
    ), 'the pager state') : 'hidden')->toBe('hidden');

    expect(mustBeString($page->script(
        '(() => document.querySelector(".provider-directory-count").textContent.replace(/\s+/g, " ").trim())()'
    ), 'the result count'))->toBe('3 providers');

    // A name nobody has brings up the "no results" message. Its own Reset button hides the
    // message again, so the focus goes to the list (#2536)
    $page->script('(() => { const i = document.querySelector("[data-fad-search]");'
        .' i.value = "khan"; i.dispatchEvent(new Event("input", { bubbles: true })); return 1; })()');

    $messageShown = fn (): bool => $page->script(
        '(() => getComputedStyle(document.querySelector(".ajax-filter-message")).display !== "none")()'
    ) === true;

    for ($waited = 0.0; $waited <= 5.0 && ! $messageShown(); $waited += 0.2) {
        $page->wait(0.2);
    }

    expect($messageShown())->toBeTrue();

    $page->script('(() => { const b = document.querySelector(".ajax-filter-message button");'
        .' b.focus(); b.click(); return 1; })()');

    expect($state('d.visibleCount'))->toBe('14')
        ->and($page->script('document.activeElement === document.querySelector("[data-fad-card]").parentElement'))->toBeTrue();

    assertNoAppJavaScriptErrors($page);
});

it('binds the site-search type-ahead to the /search input, keyboard included', function (): void {
    // The shipped /search view, rendered with no query. `fetch` is stubbed on the page
    // before anything is typed, so the suggestions come from the stub rather than an
    // index: what is under test is the binding of siteSearchTypeahead's handlers and
    // ARIA attributes under the CSP build, which the add-on's site-search-typeahead.test.js
    // cannot reach from jsdom. Keys are REAL key presses, not synthetic events, because
    // a browser's own Escape on a search field clears it and only a real press shows it.
    $page = renderAetherSearchPage(['index' => 'people']);

    expect($page)->toContain('x-data="siteSearchTypeahead"')
        ->toContain('data-index="people"');

    writeNonFormControlsFixture($page);

    $page = visit('/__non_form_alpine_controls_fixture.html');

    $page->script('(() => { window.__typeaheadRequests = [];'
        .' window.fetch = async (url) => { window.__typeaheadRequests.push(String(url));'
        .'   return new Response(JSON.stringify({ results: ['
        .'     { title: "Leonard McCoy", url: "/people/leonard-mccoy", type: "Person" },'
        .'     { title: "Cardiology", url: "/cardiology", type: "Area of Expertise" } ] }),'
        .'     { status: 200, headers: { "Content-Type": "application/json" } }); };'
        .' return 1; })()');

    $state = fn (string $expr): string => readComponentState($page, '.site-search-typeahead', $expr);
    $attr = fn (string $name): string => mustBeString($page->script(
        '(() => String(document.querySelector("#site-search-q").getAttribute('.json_encode($name).')))()'
    ), 'the input attribute');
    $value = fn (): string => mustBeString($page->script('(() => document.querySelector("#site-search-q").value)()'), 'the input value');

    expect($state('d.open'))->toBe('false')
        ->and($attr('aria-expanded'))->toBe('false');

    // Typing reaches the component through x-model and @input, and the debounced request
    // fires against the index of the page's active tab
    $page->type('#site-search-q', 'card');

    // Wait on what the assertions below read: the options, which x-for renders, AND the
    // listbox's visibility, which the x-show effect applies. They need not land in the
    // same read, so polling on the options alone let a macOS run see 3 options in a
    // listbox still at display:none (#591).
    for ($waited = 0.0; $waited <= 15.0; $waited += 0.2) {
        if ($page->script('(() => { const list = document.querySelector("#site-search-suggestions");'
            .' return list.querySelectorAll("[role=option]").length === 3'
            .' && getComputedStyle(list).display !== "none"; })()') === true) {
            break;
        }

        $page->wait(0.2);
    }

    expect($page->script('(() => window.__typeaheadRequests.join(","))()'))->toBe('/!/search/suggestions?q=card&index=people&site=default')
        ->and($state('d.open'))->toBe('true')
        ->and($attr('aria-expanded'))->toBe('true')
        ->and($page->script('(() => document.querySelectorAll("#site-search-suggestions [role=option]").length)()'))->toBe(3)
        ->and($page->script('(() => getComputedStyle(document.querySelector("#site-search-suggestions")).display)()'))->not->toBe('none');

    // The arrow keys move the active option, reflected on the input for assistive technology
    $page->keys('#site-search-q', 'ArrowDown');
    expect($attr('aria-activedescendant'))->toBe('site-search-suggestions-option-0')
        ->and($page->script('(() => document.querySelector("#site-search-suggestions-option-0").getAttribute("aria-selected"))()'))->toBe('true');

    $page->keys('#site-search-q', 'ArrowUp');
    expect($attr('aria-activedescendant'))->toBe('site-search-suggestions-option-all');

    // A real Escape closes the list and KEEPS the query: the browser's own clearing of a
    // search field is prevented
    $page->keys('#site-search-q', 'Escape');
    expect($state('d.open'))->toBe('false')
        ->and($attr('aria-expanded'))->toBe('false')
        ->and($value())->toBe('card');

    // The list reopens on the current answer, then closes when focus leaves the widget
    $page->keys('#site-search-q', 'ArrowDown');
    expect($state('d.open'))->toBe('true');

    $page->keys('#site-search-q', 'Tab');
    expect($state('d.open'))->toBe('false');

    assertNoAppJavaScriptErrors($page);
});
