<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/*
 | Browser check for the heading of a sent campaign's archive page
 | (UAMS-Web/uams-statamic#2430). The site's `main` has no padding, so the
 | heading used to touch the left edge of the window. It now starts and ends
 | where the text of the 600px-wide email below it does. Only a real browser
 | lays the page out, so this reads the compiled `uams_2020/app.scss` bundle
 | in a static fixture: it needs neither the `content/` submodule nor
 | Statamic front-end routing.
 |
 | @command vendor/bin/pest tests/Browser/CampaignArchiveHeadingTest.php
 */

$fixture = '';

beforeEach(function () use (&$fixture): void {
    /** @var array<string, array{file: string}> $manifest */
    $manifest = json_decode(File::get(public_path('build/manifest.json')), true);
    $cssFile = $manifest['resources/scss/bootstrap/uams_2020/app.scss']['file'] ?? null;

    expect($cssFile)->not->toBeNull(
        'The uams_2020 app.scss bundle is missing from the Vite manifest; run `npm run build`.'
    );

    // The add-on's archive markup: the heading, then the email's own 600px container and 32px text inset
    $body = <<<'HTML'
        <main class="content col-sm-12" id="genesis-content">
            <article class="aeb-archive">
                <h1 id="heading">Bridge report: sickbay updates for the whole crew</h1>
                <div style="max-width: 600px; margin: 0 auto;"><p id="email-text" style="margin: 0 32px;">All decks report ready.</p></div>
            </article>
        </main>
        HTML;

    $fixture = public_path('__campaign_archive_heading_fixture.html');
    File::put(
        $fixture,
        '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>Campaign archive heading fixture</title>'
        .'<link rel="stylesheet" href="/build/'.$cssFile.'"></head>'
        .'<body>'.$body.'</body></html>'
    );
});

afterEach(function () use (&$fixture): void {
    if ($fixture !== '' && File::exists($fixture)) {
        File::delete($fixture);
    }
});

it('lines the archive heading up with the text of the email below it', function (int $width): void {
    $page = visit('/__campaign_archive_heading_fixture.html');
    $page->resize($width, 900);

    // The heading's text box is its box less its padding
    /** @var array{heading: array{int, int}, email: array{int, int}} $edges */
    $edges = $page->script('() => {
        const edges = (id) => {
            const el = document.getElementById(id), b = el.getBoundingClientRect(), s = getComputedStyle(el);
            return [Math.round(b.left + parseFloat(s.paddingLeft)), Math.round(b.right - parseFloat(s.paddingRight))];
        };
        return { heading: edges("heading"), email: edges("email-text") };
    }');

    expect($edges['heading'])->toBe($edges['email']);
})->with([
    'the narrowest phone' => [320],
    'a phone' => [390],
    'a desktop' => [1280],
]);
