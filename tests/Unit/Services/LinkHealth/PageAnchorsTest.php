<?php

declare(strict_types=1);

use App\Services\LinkHealth\PageAnchors;

covers(PageAnchors::class);

/**
 * Coverage for reading the sections of a page from its HTML (UAMS-Web/uams-statamic#176).
 *
 * @command  php artisan test --compact tests/Unit/Services/LinkHealth/PageAnchorsTest.php
 */
const PA_HTML = 'text/html; charset=UTF-8';

it('finds a section by an id or by the name of a link', function (string $html, string $fragment): void {
    $page = PageAnchors::fromAnswer(200, PA_HTML, $html);

    expect($page->problem)->toBeNull()
        ->and($page->has($fragment))->toBeTrue();
})->with([
    'an id' => ['<h2 id="admissions">Admissions</h2>', 'admissions'],
    'an id without quotes' => ['<h2 id=admissions class=big>Admissions</h2>', 'admissions'],
    'the name of a link' => ['<a name="admissions"></a>', 'admissions'],
    'the name of a link that also has an id' => ['<a id="other" name="admissions"></a>', 'admissions'],
    'the id of a link that also has a name' => ['<a id="admissions" name="other"></a>', 'admissions'],
    'a section after others' => ['<p id="one"></p><p id="two"></p><p id="admissions"></p>', 'admissions'],
    'a numeric id' => ['<h2 id="2027">2027</h2>', '2027'],
    'an encoded fragment' => ['<h2 id="visiting hours">Hours</h2>', 'visiting%20hours'],
    'an id that is itself percent-encoded' => ['<h2 id="visiting%20hours">Hours</h2>', 'visiting%20hours'],
    'an accented id in a page that names no encoding' => ['<h2 id="café">Café</h2>', 'caf%C3%A9'],
    'an accented id in a page in its own encoding' => ["<meta charset=\"iso-8859-1\"><h2 id=\"caf\xE9\">Caf\xE9</h2>", 'caf%C3%A9'],
]);

it('does not find what a browser would not go to', function (string $html): void {
    $page = PageAnchors::fromAnswer(200, PA_HTML, $html);

    expect($page->problem)->toBeNull()
        ->and($page->has('admissions'))->toBeFalse();
})->with([
    'a comment' => ['<!-- <h2 id="admissions">Admissions</h2> -->'],
    'a script' => ['<script>const html = \'<h2 id="admissions">\';</script>'],
    'text' => ['<p>Write id="admissions" on the heading.</p>'],
    'the name of a form field' => ['<input name="admissions">'],
    'the name of a form field with an id' => ['<input id="other" name="admissions">'],
    'another case' => ['<h2 id="Admissions">Admissions</h2>'],
    'a longer id' => ['<h2 id="admissions-office">Office</h2>'],
    'an empty page' => [''],
]);

it('does not read a page that did not answer with success', function (int $status): void {
    $page = PageAnchors::fromAnswer($status, PA_HTML, '<h2 id="admissions"></h2>');

    expect($page->problem)->toBe('The page answered with status '.$status.', so its sections were not checked')
        ->and($page->has('admissions'))->toBeFalse();
})->with([404, 500, 302, 199, 201]);

it('does not read an answer that is not HTML', function (string $type): void {
    $page = PageAnchors::fromAnswer(200, $type, '<h2 id="admissions"></h2>');

    expect($page->problem)->toBe('The address is not a web page ('.$type.'), so it has no section to check')
        ->and($page->has('admissions'))->toBeFalse();
})->with(['application/pdf', 'text/plain; charset=UTF-8', '']);

it('reads each way of naming HTML', function (string $type): void {
    expect(PageAnchors::fromAnswer(200, $type, '<h2 id="admissions"></h2>')->has('admissions'))->toBeTrue();
})->with(['text/html', 'TEXT/HTML', 'text/html ;charset=utf-8', 'application/xhtml+xml']);
