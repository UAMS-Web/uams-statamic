<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/*
 | Browser check for the padding around a full-width page header (UAMS-Web/uams-statamic#1928).
 | A graphic or landing-page header is a `uams-module` and the article's first
 | child, so the article's own padding used to leave a band of white around it
 | and none between it and the first paragraph. The header is now pulled out
 | over that padding, and the same padding is kept below it. A normal header
 | keeps the article's padding. Only a real browser applies the media queries
 | and the layout, so this reads them from the compiled `uams_2020/app.scss`
 | bundle in a static fixture: it needs neither the `content/` submodule nor
 | Statamic front-end routing.
 |
 | The theme's `sm` breakpoint is 768px; the article padding is 2rem (32px)
 | below it and 3rem (48px) from it up.
 |
 | @command vendor/bin/pest tests/Browser/EntryHeaderPaddingTest.php
 */

$fixture = '';

beforeEach(function () use (&$fixture): void {
    /** @var array<string, array{file: string}> $manifest */
    $manifest = json_decode(File::get(public_path('build/manifest.json')), true);
    $cssFile = $manifest['resources/scss/bootstrap/uams_2020/app.scss']['file'] ?? null;

    expect($cssFile)->not->toBeNull(
        'The uams_2020 app.scss bundle is missing from the Vite manifest; run `npm run build`.'
    );

    // The article markup `layout/_article` renders, once with the graphic
    // header (a full-width module) and once with the normal one.
    $body = <<<'HTML'
        <main>
            <article class="pages type-pages status-publish entry" id="graphic">
                <header class="entry-header uams-module extra-padding graphic-title bg-red" id="graphic-header">
                    <div class="text-container"><div class="graphic-title-heading"><h1>Have You Experienced an Act of Kindness?</h1></div></div>
                </header>
                <div class="entry-content clearfix content-width" id="graphic-content"><p id="graphic-p">Share your story.</p></div>
            </article>
            <article class="pages type-pages status-publish entry" id="normal">
                <header class="entry-header entry-header--default" id="normal-header"><h1>About</h1></header>
                <div class="entry-content clearfix content-width" id="normal-content"><p id="normal-p">Share your story.</p></div>
            </article>
        </main>
        HTML;

    $fixture = public_path('__entry_header_padding_fixture.html');
    File::put(
        $fixture,
        '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>Entry header padding fixture</title>'
        .'<link rel="stylesheet" href="/build/'.$cssFile.'"></head>'
        .'<body class="page-template-default">'.$body.'</body></html>'
    );
});

afterEach(function () use (&$fixture): void {
    if ($fixture !== '' && File::exists($fixture)) {
        File::delete($fixture);
    }
});

/**
 * The JavaScript that reads the rendered box of each fixture element, rounded
 * to whole pixels, keyed by element id.
 */
function entryHeaderPaddingBoxesScript(): string
{
    return '() => {
        const boxes = {};
        for (const id of ["graphic", "graphic-header", "graphic-p", "normal", "normal-header", "normal-p"]) {
            const b = document.getElementById(id).getBoundingClientRect();
            boxes[id] = { left: Math.round(b.left), top: Math.round(b.top), right: Math.round(b.right), bottom: Math.round(b.bottom) };
        }
        return boxes;
    }';
}

it('runs a graphic header to the article edges and pads the space below it', function (int $width, int $padding): void {
    $page = visit('/__entry_header_padding_fixture.html');
    $page->resize($width, 900);

    /** @var array<string, array{left: int, top: int, right: int, bottom: int}> $box */
    $box = $page->script(entryHeaderPaddingBoxesScript());

    // The header covers the article's padding on the top and both sides.
    expect($box['graphic-header']['left'])->toBe($box['graphic']['left']);
    expect($box['graphic-header']['right'])->toBe($box['graphic']['right']);
    expect($box['graphic-header']['top'])->toBe($box['graphic']['top']);

    // The first paragraph sits one padding below the header.
    expect($box['graphic-p']['top'] - $box['graphic-header']['bottom'])->toBe($padding);
})->with([
    'a phone' => [390, 32],
    'the last width below sm' => [767, 32],
    'the first sm width' => [768, 48],
    'a desktop' => [1200, 48],
]);

it('keeps the text column where a normal header page has it', function (int $width): void {
    $page = visit('/__entry_header_padding_fixture.html');
    $page->resize($width, 900);

    /** @var array<string, array{left: int, top: int, right: int, bottom: int}> $box */
    $box = $page->script(entryHeaderPaddingBoxesScript());

    expect($box['graphic-p']['left'])->toBe($box['normal-p']['left']);
    expect($box['graphic-p']['right'])->toBe($box['normal-p']['right']);
})->with([390, 1200]);

it('leaves a normal header inside the article padding', function (int $width, int $padding): void {
    $page = visit('/__entry_header_padding_fixture.html');
    $page->resize($width, 900);

    /** @var array<string, array{left: int, top: int, right: int, bottom: int}> $box */
    $box = $page->script(entryHeaderPaddingBoxesScript());

    expect($box['normal-header']['left'] - $box['normal']['left'])->toBe($padding);
    expect($box['normal-header']['top'] - $box['normal']['top'])->toBe($padding);
})->with([
    'a phone' => [390, 32],
    'a desktop' => [1200, 48],
]);
