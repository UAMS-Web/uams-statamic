<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/*
 | Browser check for `text-wrap` on centered block text (UAMS-Web/uams-statamic#1745).
 | Greedy wrapping puts nearly all of a short centered paragraph on its first
 | line, so the theme sets `text-wrap: balance` (or `pretty`, for longer
 | intros) only where that text is centered, and resets it to `wrap` wherever
 | the same element turns left-aligned. Only a real browser applies both the
 | media queries and the line breaking, so this reads them from the compiled
 | `uams_2020/app.scss` bundle in a static fixture: it needs neither the
 | `content/` submodule nor Statamic front-end routing.
 |
 | The theme's `sm` breakpoint is 768px (see `$grid-breakpoints` in
 | `variables.scss`), which is where the hero body turns left-aligned.
 |
 | @command vendor/bin/pest tests/Browser/CenteredTextWrapTest.php
 */

$fixture = '';

beforeEach(function () use (&$fixture): void {
    /** @var array<string, array{file: string}> $manifest */
    $manifest = json_decode(File::get(public_path('build/manifest.json')), true);
    $cssFile = $manifest['resources/scss/bootstrap/uams_2020/app.scss']['file'] ?? null;

    expect($cssFile)->not->toBeNull(
        'The uams_2020 app.scss bundle is missing from the Vite manifest; run `npm run build`.'
    );

    // One instance of each block this issue changed, with the markup and the
    // classes the stylesheets key off. The hero body is the live home page's.
    $body = <<<'HTML'
        <div class="hero">
            <div class="carousel-item active">
                <div class="text-container">
                    <div class="inner-container">
                        <h2>Educating Health Care Professionals</h2>
                        <p id="hero-body">UAMS graduates are skilled specialists in virtually every field of&nbsp;medicine.</p>
                    </div>
                </div>
            </div>
        </div>
        <section class="uams-module">
            <h2 class="module-title" id="intro-title"><span class="title">UAMS Northwest Regional Campus</span></h2>
            <div class="module-description" id="intro-description"><p>At UAMS Health, we provide world-class care for patients across Arkansas, with specialists in every field.</p></div>
        </section>
        <section class="uams-module action-bar">
            <div class="inner-container">
                <h3 class="h5">Students</h3>
                <p id="action-bar-body">Information about UAMS programs, campus life, resources and more.</p>
            </div>
        </section>
        <section class="uams-module link-list link-list-layout-split">
            <div class="row">
                <div class="heading">
                    <div class="text-container"><h2 class="module-title" id="link-list-title"><span class="title">Additional Links</span></h2></div>
                </div>
                <div class="list"><p id="link-list-body">Find a list of links for UAMS students, faculty and staff.</p></div>
            </div>
        </section>
        <section class="uams-module cta-bar cta-bar-centered bg-blue">
            <div class="inner-container"><div class="cta-body"><div class="text-container">
                <p id="cta-centered-body">Follow Chancellor Patterson on <a href="#">Instagram</a> and <a href="#">Twitter</a>.</p>
            </div></div></div>
        </section>
        <section class="uams-module cta-bar cta-bar-weighted bg-blue">
            <div class="inner-container"><div class="cta-body"><div class="text-container">
                <p id="cta-weighted-body">Follow Chancellor Patterson on <a href="#">Instagram</a> and <a href="#">Twitter</a>.</p>
            </div></div></div>
        </section>
        <div class="sidebar">
            <div class="widget">
                <div class="inner-container"><h2 class="module-title" id="sidebar-title"><span class="title">Related Resources</span></h2></div>
            </div>
        </div>
        HTML;

    $fixture = public_path('__centered_text_wrap_fixture.html');
    File::put(
        $fixture,
        '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>Centered text-wrap fixture</title>'
        .'<link rel="stylesheet" href="/build/'.$cssFile.'"></head>'
        .'<body>'.$body.'</body></html>'
    );
});

afterEach(function () use (&$fixture): void {
    if ($fixture !== '' && File::exists($fixture)) {
        File::delete($fixture);
    }
});

/**
 * The JavaScript that measures an element's rendered lines: the width of each
 * line box its text nodes produce, top to bottom, with `text-wrap` as styled
 * (`styled`) and forced to plain `wrap` (`greedy`).
 */
function centeredTextWrapLineScript(string $id): string
{
    return '() => {
        const el = document.getElementById("'.$id.'");
        const lines = () => {
            const rows = {};
            const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
            let node;
            while ((node = walker.nextNode())) {
                const range = document.createRange();
                range.selectNodeContents(node);
                for (const rect of range.getClientRects()) {
                    if (rect.width < 1) continue;
                    const key = Math.round(rect.top / 4);
                    rows[key] = rows[key] || [rect.left, rect.right];
                    rows[key][0] = Math.min(rows[key][0], rect.left);
                    rows[key][1] = Math.max(rows[key][1], rect.right);
                }
            }
            return Object.keys(rows).sort((a, b) => a - b).map((k) => rows[k][1] - rows[k][0]);
        };
        const styled = lines();
        el.style.textWrap = "wrap";
        const greedy = lines();
        el.style.textWrap = "";
        return { styled, greedy };
    }';
}

it('balances the hero body only while it is centered, below the 768px breakpoint', function (int $width, string $wrapStyle, string $textAlign): void {
    $page = visit('/__centered_text_wrap_fixture.html');
    $page->resize($width, 900);

    /** @var array{wrapStyle: string, textAlign: string} $style */
    $style = $page->script('() => {
        const cs = getComputedStyle(document.getElementById("hero-body"));
        return { wrapStyle: cs.textWrapStyle, textAlign: cs.textAlign };
    }');

    expect($style)->toBe(['wrapStyle' => $wrapStyle, 'textAlign' => $textAlign]);
})->with([
    'a phone, centered' => [390, 'balance', 'center'],
    'the last centered width' => [767, 'balance', 'center'],
    'the first left-aligned width' => [768, 'auto', 'left'],
    'a desktop, left-aligned' => [1200, 'auto', 'left'],
]);

it('evens out a two-line centered hero body', function (): void {
    $page = visit('/__centered_text_wrap_fixture.html');
    $page->resize(700, 900);

    /** @var array{styled: array{float, float}, greedy: array{float, float}} $lines */
    $lines = $page->script(centeredTextWrapLineScript('hero-body'));

    // Same number of lines either way; balancing only moves the break.
    expect($lines['styled'])->toHaveCount(2);
    expect($lines['greedy'])->toHaveCount(2);

    // Greedy wrapping leaves a long first line and a short second one; the
    // styled lines come out close to the same length.
    /** @param array{float, float} $widths */
    $evenness = fn (array $widths): float => min($widths) / max($widths);

    expect($evenness($lines['greedy']))->toBeLessThan(0.5);
    expect($evenness($lines['styled']))->toBeGreaterThan(0.8);
});

it('leaves a hero body that fits on one line unchanged', function (): void {
    $page = visit('/__centered_text_wrap_fixture.html');
    $page->resize(700, 900);

    /** @var array{styled: list<float>, greedy: list<float>} $lines */
    $lines = $page->script('() => {
        document.getElementById("hero-body").textContent = "UAMS graduates";
        return ('.centeredTextWrapLineScript('hero-body').')();
    }');

    expect($lines['styled'])->toHaveCount(1);
    expect($lines['styled'])->toBe($lines['greedy']);
});

it('sets a non-greedy text-wrap only on centered text', function (int $width, array $expected): void {
    $page = visit('/__centered_text_wrap_fixture.html');
    $page->resize($width, 900);

    /** @var array{styles: array<string, string>, offCenter: list<string>} $result */
    $result = $page->script('() => {
        const styles = {};
        for (const id of ["hero-body", "intro-title", "intro-description", "action-bar-body", "link-list-title", "link-list-body", "cta-centered-body", "cta-weighted-body", "sidebar-title"]) {
            styles[id] = getComputedStyle(document.getElementById(id)).textWrapStyle;
        }
        const offCenter = [];
        for (const el of document.body.querySelectorAll("*")) {
            const cs = getComputedStyle(el);
            if ((cs.textWrapStyle === "balance" || cs.textWrapStyle === "pretty") && cs.textAlign !== "center") {
                offCenter.push(el.id || el.className || el.tagName);
            }
        }
        return { styles, offCenter };
    }');

    expect($result['styles'])->toBe($expected);
    expect($result['offCenter'])->toBe([]);
})->with([
    'a phone' => [390, [
        'hero-body' => 'balance',
        'intro-title' => 'balance',
        'intro-description' => 'pretty',
        'action-bar-body' => 'balance',
        'link-list-title' => 'balance',
        'link-list-body' => 'balance',
        'cta-centered-body' => 'balance',
        'cta-weighted-body' => 'balance',
        'sidebar-title' => 'balance',
    ]],
    'a desktop' => [1200, [
        'hero-body' => 'auto',
        'intro-title' => 'balance',
        'intro-description' => 'pretty',
        'action-bar-body' => 'balance',
        'link-list-title' => 'auto',
        'link-list-body' => 'auto',
        'cta-centered-body' => 'balance',
        'cta-weighted-body' => 'auto',
        'sidebar-title' => 'auto',
    ]],
]);
