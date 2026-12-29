<?php

declare(strict_types=1);

// cspell:ignore Cehi Flotte Hzre Tczkc xpacket tdmrep useplus xmpmeta

use App\Services\Assets\KeptImageDetails;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

covers(KeptImageDetails::class);

/**
 * Wrap properties in a packet, as an editing program writes one.
 *
 * @param  string  $properties  The elements inside the description.
 * @param  string  $attributes  Properties written as its attributes instead.
 */
function keptDetailsXmp(string $properties = '', string $attributes = ''): string
{
    return '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/">'
        .'<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about=""'
        .' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"'
        .' xmlns:xmpRights="http://ns.adobe.com/xap/1.0/rights/" xmlns:plus="http://ns.useplus.org/ldf/xmp/1.0/"'
        .' xmlns:cc="http://creativecommons.org/ns#" xmlns:tdm="http://www.w3.org/ns/tdmrep/"'
        .' xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" '.$attributes.'>'
        .$properties.'</rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
}

/**
 * Take the properties back out of a packet the class wrote.
 */
function keptDetailsBody(?string $packet): string
{
    return preg_match('~<rdf:Description[^>]*>(.*)</rdf:Description>~s', (string) $packet, $match) === 1 ? $match[1] : '';
}

it('keeps each listed property and drops the rest', function (string $given, string $kept): void {
    $private = '<photoshop:City>Iowa City</photoshop:City><photoshop:Credit>Starfleet</photoshop:Credit>'
        .'<plus:ImageSupplierImageID>NCC-1701</plus:ImageSupplierImageID>';

    $packet = (new KeptImageDetails)->packet(keptDetailsXmp($private.$given), [], null);

    expect(keptDetailsBody($packet))->toBe($kept);
})->with([
    'photographers' => [
        '<dc:creator><rdf:Seq><rdf:li>Nyota Uhura</rdf:li><rdf:li>Hikaru Sulu</rdf:li></rdf:Seq></dc:creator>',
        '<dc:creator><rdf:Seq><rdf:li>Nyota Uhura</rdf:li><rdf:li>Hikaru Sulu</rdf:li></rdf:Seq></dc:creator>',
    ],
    'copyright notice in two languages' => [
        '<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">© Starfleet</rdf:li><rdf:li xml:lang="fr">© Flotte</rdf:li></rdf:Alt></dc:rights>',
        '<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">© Starfleet</rdf:li><rdf:li xml:lang="fr">© Flotte</rdf:li></rdf:Alt></dc:rights>',
    ],
    'copyright flag' => ['<xmpRights:Marked>True</xmpRights:Marked>', '<xmpRights:Marked>True</xmpRights:Marked>'],
    'rights owner' => [
        '<xmpRights:Owner><rdf:Bag><rdf:li>Starfleet</rdf:li></rdf:Bag></xmpRights:Owner>',
        '<xmpRights:Owner><rdf:Bag><rdf:li>Starfleet</rdf:li></rdf:Bag></xmpRights:Owner>',
    ],
    'usage terms' => [
        '<xmpRights:UsageTerms><rdf:Alt><rdf:li xml:lang="x-default">Web &amp; print</rdf:li></rdf:Alt></xmpRights:UsageTerms>',
        '<xmpRights:UsageTerms><rdf:Alt><rdf:li xml:lang="x-default">Web &amp; print</rdf:li></rdf:Alt></xmpRights:UsageTerms>',
    ],
    'license page' => [
        '<xmpRights:WebStatement rdf:resource="https://example.com/terms"/>',
        '<xmpRights:WebStatement>https://example.com/terms</xmpRights:WebStatement>',
    ],
    'license link' => [
        '<cc:license rdf:resource="https://example.com/by"/>',
        '<cc:license rdf:resource="https://example.com/by"/>',
    ],
    'copyright owner' => [
        '<plus:CopyrightOwner><rdf:Seq><rdf:li><rdf:Description plus:CopyrightOwnerName="Starfleet"/></rdf:li></rdf:Seq></plus:CopyrightOwner>',
        '<plus:CopyrightOwner><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:CopyrightOwnerName>Starfleet</plus:CopyrightOwnerName></rdf:li></rdf:Seq></plus:CopyrightOwner>',
    ],
    'licensor, without the contact details' => [
        '<plus:Licensor><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:LicensorName>Memory Alpha</plus:LicensorName>'
            .'<plus:LicensorEmail>desk@example.com</plus:LicensorEmail><plus:LicensorTelephone1>555-0100</plus:LicensorTelephone1>'
            .'<plus:LicensorURL>https://example.com/buy</plus:LicensorURL></rdf:li></rdf:Seq></plus:Licensor>',
        '<plus:Licensor><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:LicensorName>Memory Alpha</plus:LicensorName>'
            .'<plus:LicensorURL>https://example.com/buy</plus:LicensorURL></rdf:li></rdf:Seq></plus:Licensor>',
    ],
    'supplier' => [
        '<plus:ImageSupplier><rdf:Seq><rdf:li plus:ImageSupplierName="Memory Alpha" plus:ImageSupplierID="7"/></rdf:Seq></plus:ImageSupplier>',
        '<plus:ImageSupplier><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:ImageSupplierName>Memory Alpha</plus:ImageSupplierName>'
            .'<plus:ImageSupplierID>7</plus:ImageSupplierID></rdf:li></rdf:Seq></plus:ImageSupplier>',
    ],
    'other restrictions' => [
        '<plus:OtherConstraints><rdf:Alt><rdf:li xml:lang="x-default">No covers</rdf:li></rdf:Alt></plus:OtherConstraints>',
        '<plus:OtherConstraints><rdf:Alt><rdf:li xml:lang="x-default">No covers</rdf:li></rdf:Alt></plus:OtherConstraints>',
    ],
    'data mining' => [
        '<plus:DataMining>http://ns.useplus.org/ldf/vocab/DMI-PROHIBITED</plus:DataMining><tdm:reservation>1</tdm:reservation><tdm:policy>https://example.com/tdm</tdm:policy>',
        '<plus:DataMining>http://ns.useplus.org/ldf/vocab/DMI-PROHIBITED</plus:DataMining><tdm:reservation>1</tdm:reservation><tdm:policy>https://example.com/tdm</tdm:policy>',
    ],
    'digital source type' => [
        '<Iptc4xmpExt:DigitalSourceType>http://cv.iptc.org/newscodes/digitalsourcetype/composite</Iptc4xmpExt:DigitalSourceType>',
        '<Iptc4xmpExt:DigitalSourceType>http://cv.iptc.org/newscodes/digitalsourcetype/composite</Iptc4xmpExt:DigitalSourceType>',
    ],
    'none of them' => ['', ''],
    'an email address as a link' => [
        '<xmpRights:WebStatement>mailto:uhura@example.com</xmpRights:WebStatement><cc:license rdf:resource="mailto:uhura@example.com"/>',
        '',
    ],
    'text as a flag' => ['<xmpRights:Marked>Call Nyota Uhura</xmpRights:Marked>', ''],
    'text as a source type' => ['<Iptc4xmpExt:DigitalSourceType>Call Nyota Uhura</Iptc4xmpExt:DigitalSourceType>', ''],
    'text as a language' => [
        '<dc:rights><rdf:Alt><rdf:li xml:lang="Call Uhura">© Starfleet</rdf:li></rdf:Alt></dc:rights>',
        '<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">© Starfleet</rdf:li></rdf:Alt></dc:rights>',
    ],
    'contact details inside a licensor' => [
        '<plus:Licensor><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:LicensorName>Memory Alpha</plus:LicensorName>'
        .'<plus:LicensorID><b>uhura@example.com</b></plus:LicensorID><plus:LicensorURL>mailto:uhura@example.com</plus:LicensorURL>'
        .'</rdf:li></rdf:Seq></plus:Licensor>',
        '<plus:Licensor><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:LicensorName>Memory Alpha</plus:LicensorName></rdf:li></rdf:Seq></plus:Licensor>',
    ],
    'a name with a joining character' => [
        "<dc:creator><rdf:Seq><rdf:li>\u{0646}\u{06CC}\u{200C}\u{0627}</rdf:li></rdf:Seq></dc:creator>",
        "<dc:creator><rdf:Seq><rdf:li>\u{0646}\u{06CC}\u{200C}\u{0627}</rdf:li></rdf:Seq></dc:creator>",
    ],
]);

it('reads properties written as attributes', function (): void {
    $packet = (new KeptImageDetails)->packet(
        keptDetailsXmp('', 'xmpRights:WebStatement="https://example.com/terms" photoshop:City="Iowa City"'),
        [],
        null
    );

    expect(keptDetailsBody($packet))->toBe('<xmpRights:WebStatement>https://example.com/terms</xmpRights:WebStatement>');
});

it('takes the photographer and the notice from the older blocks only when the packet has none', function (): void {
    $details = new KeptImageDetails;
    $own = keptDetailsXmp('<dc:creator><rdf:Seq><rdf:li>Nyota Uhura</rdf:li></rdf:Seq></dc:creator>');

    expect(keptDetailsBody($details->packet(null, ['Hikaru Sulu'], "© Starfleet\0")))->toBe(
        '<dc:creator><rdf:Seq><rdf:li>Hikaru Sulu</rdf:li></rdf:Seq></dc:creator>'
        .'<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">© Starfleet</rdf:li></rdf:Alt></dc:rights>'
    )->and(keptDetailsBody($details->packet($own, ['Hikaru Sulu'], null)))->toContain('Nyota Uhura')->not->toContain('Sulu');
});

it('has nothing to keep from a packet that is missing, empty, damaged or defines entities', function (?string $xmp): void {
    expect((new KeptImageDetails)->packet($xmp, ['  '], ' '))->toBeNull();
})->with([
    'missing' => [null],
    'empty' => [''],
    'no properties' => [keptDetailsXmp()],
    'only spaces' => [keptDetailsXmp('<xmpRights:Marked>  </xmpRights:Marked>')],
    'damaged' => ['<x:xmpmeta><rdf:RDF>'],
    'entities in another encoding' => [mb_convert_encoding(
        '<?xml version="1.0" encoding="UTF-16BE"?><!DOCTYPE x [<!ENTITY a "true">]>'
        .substr(keptDetailsXmp('<xmpRights:Marked>&a;</xmpRights:Marked>'), 54),
        'UTF-16BE'
    )],
    'entities' => ['<!DOCTYPE x [<!ENTITY a "b">]>'.substr(keptDetailsXmp('<xmpRights:Marked>&a;</xmpRights:Marked>'), 54)],
]);

it('gives the same bytes from its own packet, so cleaning twice changes nothing', function (): void {
    $details = new KeptImageDetails;
    $first = $details->packet(keptDetailsXmp(
        '<dc:creator><rdf:Seq><rdf:li>Nyota Uhura</rdf:li></rdf:Seq></dc:creator>'
        .'<cc:license rdf:resource="https://example.com/by?a=1&amp;b=2"/>'
        .'<plus:Licensor><rdf:Seq><rdf:li plus:LicensorName="Memory Alpha"/></rdf:Seq></plus:Licensor>'
    ), [], '© Starfleet');

    expect($first)->toContain('Uhura')
        ->and($details->packet($first, [], null))->toBe($first);
});

it('drops the longest value when the packet would not fit in a JPEG', function (): void {
    $log = Log::spy();
    $packet = (new KeptImageDetails)->packet(null, ['Nyota Uhura'], str_repeat('>', 30000));

    expect(keptDetailsBody($packet))->toBe('<dc:creator><rdf:Seq><rdf:li>Nyota Uhura</rdf:li></rdf:Seq></dc:creator>');
    $log->shouldHaveReceived('warning')->once();
});
