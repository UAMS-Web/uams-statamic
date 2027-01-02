<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/*
 | Browser check that the lines above and below the title stay readable in a graphic
 | header (UAMS-Web/uams-statamic#2946). The plain header's gray is for a white page;
 | on the red header it was close to invisible. Only a real browser settles which of
 | the competing color rules wins, so this reads the painted colors from the compiled
 | `uams_2020/app.scss` bundle in a static fixture.
 |
 | @command vendor/bin/pest tests/Browser/GraphicHeaderSuperTitleTest.php
 */

$fixture = '';

beforeEach(function () use (&$fixture): void {
    /** @var array<string, array{file: string}> $manifest */
    $manifest = json_decode(File::get(public_path('build/manifest.json')), true);
    $cssFile = $manifest['resources/scss/bootstrap/uams_2020/app.scss']['file'] ?? null;

    expect($cssFile)->not->toBeNull(
        'The uams_2020 app.scss bundle is missing from the Vite manifest; run `npm run build`.'
    );

    $heading = '<h1><span class="supertitle">Above <a href="#a">link</a></span>Title<span class="subtitle">Below</span></h1>';
    $body = '<header class="entry-header entry-header--default" id="normal">'.$heading.'</header>';

    foreach (['red' => '', 'picture' => 'bg-image', 'dark' => 'bg-image full-color-dark', 'light' => 'bg-image full-color-light'] as $id => $classes) {
        $body .= '<header class="entry-header uams-module extra-padding graphic-title bg-red '.$classes.'" id="'.$id.'">'
            .'<div class="text-container"><div class="graphic-title-heading">'.$heading.'</div></div></header>';
    }

    $fixture = public_path('__graphic_super_title_fixture.html');
    File::put(
        $fixture,
        '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Graphic header super title fixture</title>'
        .'<link rel="stylesheet" href="/build/'.$cssFile.'"><style>* { transition: none !important; }</style></head>'
        .'<body><main>'.$body.'</main></body></html>'
    );
});

afterEach(function () use (&$fixture): void {
    if ($fixture !== '' && File::exists($fixture)) {
        File::delete($fixture);
    }
});

it('paints a readable super title, subtitle and link in each header', function (string $id, string $line, string $link, string $ground): void {
    $page = visit('/__graphic_super_title_fixture.html');

    /** @var array{super: string, sub: string, link: string, focus: string, contrast: float, linkContrast: float} $found */
    $found = $page->script(strtr(<<<'JS'
        () => {
            const [id, ground] = ['{id}', '{ground}'];
            const header = document.getElementById(id);
            const color = (selector) => getComputedStyle(header.querySelector(selector)).color;
            const light = (value) => {
                const [r, g, b] = value.match(/[\d.]+/g).slice(0, 3).map((c) => {
                    const s = Number(c) / 255;
                    return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
                });
                return 0.2126 * r + 0.7152 * g + 0.0722 * b;
            };
            const contrast = (one, two) => {
                const [high, low] = [light(one), light(two)].sort((a, b) => b - a);
                return Math.floor(((high + 0.05) / (low + 0.05)) * 100) / 100;
            };
            const link = color('.supertitle a');
            header.querySelector('.supertitle a').focus();
            return {
                super: color('.supertitle'),
                sub: color('.subtitle'),
                link,
                focus: color('.supertitle a'),
                contrast: contrast(color('.supertitle'), ground),
                linkContrast: Math.min(contrast(link, ground), contrast(color('.supertitle a'), ground)),
            };
        }
    JS, ['{id}' => $id, '{ground}' => $ground]));

    expect($found['super'])->toBe($line)
        ->and($found['sub'])->toBe($line)
        ->and($found['link'])->toBe($link)
        ->and($found['contrast'])->toBeGreaterThanOrEqual(4.5)
        ->and($found['linkContrast'])->toBeGreaterThanOrEqual(4.5);
})->with([
    'the plain header, unchanged' => ['normal', 'rgb(93, 91, 92)', 'rgb(157, 34, 53)', 'rgb(255, 255, 255)'],
    'the red header' => ['red', 'rgb(246, 235, 237)', 'rgb(255, 255, 255)', 'rgb(157, 34, 53)'],
    'the red header with a picture' => ['picture', 'rgb(246, 235, 237)', 'rgb(255, 255, 255)', 'rgb(157, 34, 53)'],
    'a dark picture' => ['dark', 'rgb(246, 235, 237)', 'rgb(255, 255, 255)', 'rgb(0, 0, 0)'],
    'a light picture' => ['light', 'rgb(93, 91, 92)', 'rgb(93, 91, 92)', 'rgb(255, 255, 255)'],
]);
