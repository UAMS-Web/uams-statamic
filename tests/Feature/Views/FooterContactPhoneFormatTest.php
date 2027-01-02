<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Fields\LabeledValue;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Tests for resources/views/layout/footer/contact/_contact.antlers.html (global
 * footer direct-contact): the visible phone link text is formatted to AP-style
 * national via `format_phone` (UAMS-Web/uams-statamic-archive#817), with the area code
 * in parentheses as on the WordPress sites (UAMS-Web/uams-statamic#2854), while the `tel:` href and the schema
 * `<meta>` keep the raw E.164 value so click-to-call and machine-readable schema
 * still work. The formatting is scoped to the phone link only — fax numbers are
 * left untouched. Antlers template partial; FormatPhone's value logic is owned by
 * tests/Feature/Modifiers/FormatPhoneTest.
 *
 * @command php artisan test --compact tests/Feature/Views/FooterContactPhoneFormatTest.php
 */
/**
 * @param  array<int, array<string, mixed>>  $directContact
 */
function renderFooterContact(array $directContact): string
{
    return (string) Antlers::parse('{{ partial:layout/footer/contact/contact }}', [
        'uams_multisite_settings' => [
            'physical_address' => [],
            'direct_contact' => $directContact,
        ],
    ], true);
}

it('formats the phone link display text while keeping href and meta raw E.164', function (): void {
    $out = renderFooterContact([[
        'type' => 'phone_number',
        'id' => 'abc123',
        'phone_group' => [
            'title' => 'Main Line',
            'phone' => '+15016867000',
            'phone_contactpointoption' => null,
        ],
    ]]);

    // Visible link text, and the microdata around the link.
    expect($out)->toContain('<span itemprop="telephone"><a href="tel:+15016867000">(501) 686-7000</a></span>');
    // tel: href stays raw E.164 so click-to-call still works.
    expect($out)->toContain('href="tel:+15016867000"');
    // Schema <meta> telephone value stays raw E.164 (machine-readable).
    expect($out)->toContain('<meta content="+15016867000" />');
    // The raw E.164 is never the visible link text.
    expect($out)->not->toContain('>+15016867000</a>');
});

it('leaves fax numbers untouched (format_phone is scoped to the phone link only)', function (): void {
    $out = renderFooterContact([[
        'type' => 'fax_number',
        'id' => 'def456',
        'fax_group' => [
            'title' => 'Fax',
            'fax' => '+15016867001',
        ],
    ]]);

    // Fax renders the stored value verbatim — not run through format_phone.
    expect($out)->toContain('+15016867001');
    expect($out)->not->toContain('501-686-7001');
});

it('names a phone or email link by its number or address', function (string $type, array $group, string $link): void {
    /** @var array<string, array<string, string|null>> $group */
    $out = renderFooterContact([['type' => $type, 'id' => 'ghi789', ...$group]]);

    // An `aria-labelledby` pointing at the label would replace the visible text
    // in the link's accessible name.
    expect($out)->toContain($link)
        ->not->toContain('aria-labelledby');
})->with([
    'phone' => [
        'phone_number',
        ['phone_group' => ['title' => 'Main Line', 'phone' => '+15016867000', 'phone_contactpointoption' => null]],
        '<a href="tel:+15016867000">(501) 686-7000</a>',
    ],
    'email' => [
        'email_address',
        ['email_address_group' => ['title' => 'Email', 'email_address' => 'bridge@example.com']],
        '<a href="mailto:bridge@example.com">bridge@example.com</a>',
    ],
]);

/**
 * @param  list<string>  $titles
 */
function renderFooterAddresses(array $titles): string
{
    return (string) Antlers::parse('{{ partial:layout/footer/contact/contact }}', [
        'uams_multisite_settings' => [
            'copyright_holder' => 'University of Arkansas for Medical Sciences',
            'physical_address' => array_map(fn (string $title): array => [
                'title' => $title,
                'address_group' => [
                    'street_address_1' => '4301 West Markham Street',
                    'city' => 'Little Rock',
                    'state' => new LabeledValue('AR', 'Arkansas'),
                    'zip' => '72205',
                    'country' => new LabeledValue('US', 'United States'),
                ],
            ], $titles),
            'direct_contact' => [],
        ],
    ], true);
}

it('writes the address as WordPress does, with its business microdata', function (): void {
    $out = renderFooterAddresses(['Mailing Address']);

    expect($out)->toContain('itemscope itemtype="https://schema.org/LocalBusiness"')
        ->toContain('<span itemprop="name" class="sr-only">University of Arkansas for Medical Sciences</span>')
        ->toContain('itemprop="address" itemscope itemtype="https://schema.org/PostalAddress"')
        ->toContain('<strong class="sr-only">Mailing Address:</strong>')
        ->toContain('<span itemprop="streetAddress">4301 West Markham Street</span>')
        ->toContain('<span itemprop="addressLocality">Little Rock</span>')
        ->toContain('<span itemprop="addressRegion">AR</span> <span itemprop="postalCode">72205</span>')
        ->not->toContain('Arkansas</span>,')
        ->not->toContain('United States');
});

it('shows the address labels when there is more than one address', function (): void {
    expect(renderFooterAddresses(['Mailing Address', 'Parking Address']))
        ->toContain('<strong>Parking Address:</strong>')
        ->not->toContain('class="sr-only">Parking Address');
});
