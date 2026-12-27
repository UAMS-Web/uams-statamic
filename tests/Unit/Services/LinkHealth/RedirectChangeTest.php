<?php

declare(strict_types=1);

use App\Services\LinkHealth\RedirectChange;

covers(RedirectChange::class);

/**
 * Which redirects only tidy an address and which move it (UAMS-Web/uams-statamic#172).
 *
 * @command  php artisan test --compact tests/Unit/Services/LinkHealth/RedirectChangeTest.php
 */
it('finds no change when a redirect ends where it started', function (): void {
    expect(RedirectChange::between('https://example.com/a', 'https://example.com/a'))->toBeNull();
});

it('calls a redirect that only tidies the address cosmetic', function (string $original, string $final): void {
    expect(RedirectChange::between($original, $final))->toBe(RedirectChange::Cosmetic);
})->with([
    'a trailing slash added' => ['https://example.com/a', 'https://example.com/a/'],
    'a trailing slash removed' => ['https://example.com/a/', 'https://example.com/a'],
    'a trailing slash on the home page' => ['https://example.com', 'https://example.com/'],
    'an upgrade to https' => ['http://example.com/a', 'https://example.com/a'],
    'an upgrade to https, written in capitals' => ['HTTP://example.com/a', 'HTTPS://example.com/a'],
    'an upgrade to https that names the default ports' => ['http://example.com:80/a', 'https://example.com:443/a'],
    'www added' => ['https://example.com/a', 'https://www.example.com/a'],
    'www removed' => ['https://www.example.com/a', 'https://example.com/a'],
    'a host in another case' => ['https://WWW.Example.com/a', 'https://example.com/a'],
    'all of them at once' => ['http://example.com/a?b=1#c', 'https://www.example.com/a/?b=1#c'],
    'a path that was typed unencoded' => ['http://example.com/a b', 'https://example.com/a%20b'],
    'a query that was typed unencoded' => ['http://example.com/?q=a b', 'https://example.com/?q=a%20b'],
]);

it('calls a redirect that moves the address substantive', function (string $original, string $final): void {
    expect(RedirectChange::between($original, $final))->toBe(RedirectChange::Substantive);
})->with([
    'another path' => ['https://example.com/a', 'https://example.com/b'],
    'a path in another case' => ['https://example.com/a', 'https://example.com/A'],
    'another host' => ['https://example.com/a', 'https://example.org/a'],
    'another subdomain' => ['https://example.com/a', 'https://news.example.com/a'],
    'a host that only contains www' => ['https://a.www.example.com/', 'https://a.example.com/'],
    'another port' => ['https://example.com/a', 'https://example.com:8443/a'],
    'the http port over https' => ['http://example.com/a', 'https://example.com:80/a'],
    'another query' => ['https://example.com/a?b=1', 'https://example.com/a?b=2'],
    'a query added' => ['https://example.com/a', 'https://example.com/a?b=1'],
    'another section' => ['https://example.com/a#b', 'https://example.com/a#c'],
    'https lost' => ['https://example.com/a', 'http://example.com/a'],
    'https lost, written in capitals' => ['HTTPS://example.com/a', 'HTTP://example.com/a'],
    'two addresses that cannot be parsed' => ['http:///a', 'http:///b'],
    'one address that cannot be parsed' => ['http:///', '/'],
]);

it('compares two internal paths the same way', function (string $final, RedirectChange $expected): void {
    expect(RedirectChange::between('/a', $final))->toBe($expected);
})->with([
    'a trailing slash' => ['/a/', RedirectChange::Cosmetic],
    'another path' => ['/b', RedirectChange::Substantive],
]);
