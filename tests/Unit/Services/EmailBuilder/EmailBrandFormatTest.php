<?php

declare(strict_types=1);

use App\Services\EmailBuilder\EmailBrandFormat;

/**
 * The formatting a campaign's brand is made of (#2341): a mailing address as the
 * footer's lines, and an image address made absolute against the sending site.
 *
 * @command  php artisan test --compact tests/Unit/Services/EmailBuilder/EmailBrandFormatTest.php
 */
covers(EmailBrandFormat::class);

it('formats a mailing address as footer lines', function (mixed $address, array $lines): void {
    expect(EmailBrandFormat::addressLines($address))->toBe($lines);
})->with([
    'the state as the fieldtype stores it' => [
        ['street_address' => '4301 W. Markham St.', 'city' => 'Little Rock', 'state_province_region' => 'AR', 'postal_code' => '72205', 'preset' => 'american'],
        ['4301 W. Markham St.', 'Little Rock, AR 72205'],
    ],
    'the stored state wins over a preset subfield' => [
        ['city' => 'Riverside', 'state_province_region' => 'IA', 'state_province_region_american' => 'AR'],
        ['Riverside, IA'],
    ],
    'a blank stored state falls back to the preset subfield' => [
        ['city' => 'Riverside', 'state_province_region' => ' ', 'state_province_region_american' => 'IA'],
        ['Riverside, IA'],
    ],
    'a full United States address' => [
        ['street_address' => ' 4301 W. Markham St. ', 'address_line_2' => 'Slot 600', 'city' => 'Little Rock', 'state_province_region_american' => 'AR', 'postal_code' => '72205', 'country' => 'US'],
        ['4301 W. Markham St., Slot 600', 'Little Rock, AR 72205'],
    ],
    'no second line' => [
        ['street_address' => '1 Enterprise Way', 'city' => 'Riverside', 'state_province_region_american' => 'IA', 'postal_code' => '52327'],
        ['1 Enterprise Way', 'Riverside, IA 52327'],
    ],
    'a second line with no street' => [
        ['address_line_2' => 'Deck 7', 'city' => 'Riverside'],
        ['Deck 7', 'Riverside'],
    ],
    'a Canadian province and a country' => [
        ['street_address' => '2 Starfleet Rd.', 'city' => 'Vancouver', 'state_province_region_canadian' => 'BC', 'postal_code' => 'V5K 0A1', 'country' => 'CA'],
        ['2 Starfleet Rd.', 'Vancouver, BC V5K 0A1', 'CA'],
    ],
    'an international region' => [
        ['city' => 'Paris', 'state_province_region_international' => 'Ile-de-France', 'country' => 'FR'],
        ['Paris, Ile-de-France', 'FR'],
    ],
    'a postal code with no state' => [
        ['city' => 'Riverside', 'postal_code' => '52327'],
        ['Riverside, 52327'],
    ],
    'a state with no city' => [
        ['state_province_region_american' => 'AR', 'postal_code' => '72205'],
        ['AR 72205'],
    ],
    'only a country' => [
        ['country' => 'GB'],
        ['GB'],
    ],
    'no street, so the locality is the first line' => [
        ['city' => 'Little Rock', 'country' => 'US'],
        ['Little Rock'],
    ],
    'blank parts are left out' => [
        ['street_address' => '   ', 'city' => '', 'country' => ''],
        [],
    ],
    'an empty address' => [[], []],
    'a value that is not an address' => ['4301 W. Markham St.', []],
]);

it('makes an image address absolute against the site', function (string $url, string $siteUrl, string $absolute): void {
    expect(EmailBrandFormat::absoluteUrl($url, $siteUrl))->toBe($absolute);
})->with([
    'an http address is kept' => ['http://cdn.example.org/a.png', 'https://www.uams.edu/', 'http://cdn.example.org/a.png'],
    'an https address in capitals is kept' => ['HTTPS://cdn.example.org/a.png', 'https://www.uams.edu/', 'HTTPS://cdn.example.org/a.png'],
    'a rooted address takes the site origin, not its path' => ['/raster/a.png', 'https://www.uams.edu/college/', 'https://www.uams.edu/raster/a.png'],
    'an unrooted address gains one slash' => ['raster/a.png', 'http://localhost/spock/', 'http://localhost/raster/a.png'],
    'a site port is kept' => ['/raster/a.png', 'http://localhost:8080/spock/', 'http://localhost:8080/raster/a.png'],
    'a site address with no scheme is https' => ['/raster/a.png', '//www.uams.edu/', 'https://www.uams.edu/raster/a.png'],
    'a site address with no host' => ['/raster/a.png', '', 'https:///raster/a.png'],
]);

it('reads text, trimmed, and nothing else', function (mixed $value, ?string $text): void {
    expect(EmailBrandFormat::text($value))->toBe($text);
})->with([
    'trimmed text' => ['  Kirk  ', 'Kirk'],
    'blank text' => ['   ', null],
    'empty text' => ['', null],
    'a number' => [1701, null],
    'nothing' => [null, null],
]);
