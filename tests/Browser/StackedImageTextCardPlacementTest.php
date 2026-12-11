<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/*
 | Browser check for the card placement in the stacked image and text block
 | (UAMS-Web/uams-statamic#1990). From the `sm` breakpoint the cards sit two to a
 | row, the odd card pushed to the inside of the left column and the even card
 | to the inside of the right, so each pair is one centered group. The card
 | list renders a `<link itemprop>` before its first card, and a rule counting
 | position among all children swapped odd and even, pushing each card to the
 | outside instead. Only a real browser applies the media queries and the
 | flex layout, so this reads them from the compiled `uams_2020/app.scss`
 | bundle in a static fixture: it needs neither the `content/` submodule nor
 | Statamic front-end routing.
 |
 | The fixture is the markup `page_builder/uamsweb_block_stacked` renders, with
 | four cards. The theme's `sm` breakpoint is 768px and `xl` is 1500px; a card
 | is 455px wide and the gap between two cards is 30px.
 |
 | @command vendor/bin/pest tests/Browser/StackedImageTextCardPlacementTest.php
 */

$fixture = '';

beforeEach(function () use (&$fixture): void {
    /** @var array<string, array{file: string}> $manifest */
    $manifest = json_decode(File::get(public_path('build/manifest.json')), true);
    $cssFile = $manifest['resources/scss/bootstrap/uams_2020/app.scss']['file'] ?? null;

    expect($cssFile)->not->toBeNull(
        'The uams_2020 app.scss bundle is missing from the Vite manifest; run `npm run build`.'
    );

    $card = static fn (int $n): string => <<<HTML
        <div class="item" itemprop="https://schema.org/itemListElement" itemscope itemtype="https://schema.org/ListItem">
            <meta itemprop="http://schema.org/position" content="{$n}" />
            <div class="card card-align-left" id="card-{$n}">
                <div class="card-img-top"><div style="height: 256px"></div></div>
                <div class="card-body"><h3 class="card-title h5">Card {$n}</h3><p class="card-text">Text.</p></div>
            </div>
        </div>
        HTML;

    $body = '<section class="uams-module alignfull bg-auto stacked-image-text" id="block">'
        .'<div class="container-fluid"><div class="row">'
        .'<div class="col-12"><h2 class="module-title"><span class="title">Explore UAMS</span></h2></div>'
        .'<div class="col-12"><div class="card-list" id="list" itemscope itemtype="https://schema.org/ItemList">'
        .'<link itemprop="https://schema.org/itemListOrder" href="https://schema.org/ItemListOrderAscending" />'
        .$card(1).$card(2).$card(3).$card(4)
        .'</div></div></div></div></section>';

    $fixture = public_path('__stacked_card_placement_fixture.html');
    File::put(
        $fixture,
        '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>Stacked image and text card placement fixture</title>'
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
 * The JavaScript that reads the rendered box of the list and each card,
 * rounded to whole pixels, keyed by element id.
 */
function stackedCardPlacementBoxesScript(): string
{
    return '() => {
        const boxes = {};
        for (const id of ["list", "card-1", "card-2", "card-3", "card-4"]) {
            const b = document.getElementById(id).getBoundingClientRect();
            boxes[id] = { left: Math.round(b.left), top: Math.round(b.top), right: Math.round(b.right) };
        }
        return boxes;
    }';
}

it('groups each pair of cards at the center of the list from sm up', function (int $width): void {
    $page = visit('/__stacked_card_placement_fixture.html');
    $page->resize($width, 900);

    /** @var array<string, array{left: int, top: int, right: int}> $box */
    $box = $page->script(stackedCardPlacementBoxesScript());

    foreach ([['card-1', 'card-2'], ['card-3', 'card-4']] as [$odd, $even]) {
        // Both cards of a pair share a row, 30px apart.
        expect($box[$even]['top'])->toBe($box[$odd]['top']);
        expect($box[$even]['left'] - $box[$odd]['right'])->toBe(30);

        // The pair is centered in the list, within a pixel of rounding.
        $listCenter = ($box['list']['left'] + $box['list']['right']) / 2;
        $pairCenter = ($box[$odd]['left'] + $box[$even]['right']) / 2;
        expect(abs($pairCenter - $listCenter))->toBeLessThanOrEqual(1);
    }
})->with([
    'the first sm width' => [768],
    'a desktop' => [1280],
    'the last width below xl' => [1499],
]);

it('stacks the cards in one column below sm', function (int $width): void {
    $page = visit('/__stacked_card_placement_fixture.html');
    $page->resize($width, 900);

    /** @var array<string, array{left: int, top: int, right: int}> $box */
    $box = $page->script(stackedCardPlacementBoxesScript());

    foreach (['card-2', 'card-3', 'card-4'] as $id) {
        expect($box[$id]['left'])->toBe($box['card-1']['left']);
        expect($box[$id]['top'])->toBeGreaterThan($box['card-1']['top']);
    }
})->with([
    'a phone' => [375],
    'the last width below sm' => [767],
]);
