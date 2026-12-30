<?php

declare(strict_types=1);

// cspell:ignore Addl AIMLTRAINING KONICA Organisation Rosas xmpmeta

use App\Services\Assets\EmbeddedImageDetailsReader;
use App\Services\Assets\EmbeddedMetadataBlocks;
use Tests\Support\EmbeddedMetadataFiles as Files;

covers(EmbeddedImageDetailsReader::class);

/**
 * Read the details from the given blocks.
 *
 * @return array<string, mixed>
 */
function embeddedDetails(?string $xmp = null, ?string $iptc = null, ?string $exif = null): array
{
    return (new EmbeddedImageDetailsReader)->read(new EmbeddedMetadataBlocks($xmp, $iptc, $exif));
}

it('reads a detail from XMP', function (string $property, array $expected) {
    expect(embeddedDetails(Files::xmp($property)))->toBe($expected);
})->with([
    'title' => [Files::xmpText('dc:title', 'Rose garden'), ['title' => 'Rose garden']],
    'headline' => ['<photoshop:Headline>Garden opens</photoshop:Headline>', ['headline' => 'Garden opens']],
    'description' => [Files::xmpText('dc:description', 'Roses in bloom.'), ['description' => 'Roses in bloom.']],
    'alt text' => [Files::xmpText('Iptc4xmpCore:AltTextAccessibility', 'Red roses'), ['alt_text' => 'Red roses']],
    'extended description' => [Files::xmpText('Iptc4xmpCore:ExtDescrAccessibility', 'Rows of roses'), ['extended_description' => 'Rows of roses']],
    'creators' => [
        '<dc:creator><rdf:Seq><rdf:li>Ann Example</rdf:li><rdf:li>Bo Sample</rdf:li></rdf:Seq></dc:creator>',
        ['creators' => ['Ann Example', 'Bo Sample']],
    ],
    'credit line' => ['<photoshop:Credit>Example Photos</photoshop:Credit>', ['credit_line' => 'Example Photos']],
    'source' => ['<photoshop:Source>Example Archive</photoshop:Source>', ['source' => 'Example Archive']],
    'copyright notice' => [Files::xmpText('dc:rights', '(c) 2026 Example'), ['copyright_notice' => '(c) 2026 Example']],
    'copyright owner' => [
        '<plus:CopyrightOwner><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:CopyrightOwnerName>Example Inc.</plus:CopyrightOwnerName></rdf:li></rdf:Seq></plus:CopyrightOwner>',
        ['copyright_owners' => ['Example Inc.']],
    ],
    'copyright owner, older property' => [Files::xmpList('xmpRights:Owner', ['Example Inc.']), ['copyright_owners' => ['Example Inc.']]],
    'usage terms' => [Files::xmpText('xmpRights:UsageTerms', 'One use only'), ['usage_terms' => 'One use only']],
    'license link' => ['<xmpRights:WebStatement>https://example.com/license</xmpRights:WebStatement>', ['license_url' => 'https://example.com/license']],
    'license link, not encrypted' => ['<xmpRights:WebStatement>http://example.com/license</xmpRights:WebStatement>', ['license_url' => 'http://example.com/license']],
    'Creative Commons link' => ['<cc:license rdf:resource="https://example.com/cc"/>', ['license_url' => 'https://example.com/cc']],
    'licensor' => [
        '<plus:Licensor><rdf:Seq><rdf:li><rdf:Description plus:LicensorName="Example Stock" plus:LicensorURL="https://example.com/buy" plus:LicensorEmail="a@example.com"/></rdf:li></rdf:Seq></plus:Licensor>',
        ['licensors' => ['Example Stock'], 'licensor_url' => 'https://example.com/buy'],
    ],
    'supplier' => [
        '<plus:ImageSupplier><rdf:Seq><rdf:li rdf:parseType="Resource"><plus:ImageSupplierName>Example Stock</plus:ImageSupplierName><plus:ImageSupplierID>7</plus:ImageSupplierID></rdf:li></rdf:Seq></plus:ImageSupplier>',
        ['suppliers' => ['Example Stock']],
    ],
    'other restrictions' => [Files::xmpText('plus:OtherConstraints', 'Not on covers'), ['other_restrictions' => 'Not on covers']],
    'data mining' => [
        '<plus:DataMining>http://ns.useplus.org/ldf/vocab/DMI-PROHIBITED-AIMLTRAINING</plus:DataMining>',
        ['data_mining' => 'DMI-PROHIBITED-AIMLTRAINING'],
    ],
    'digital source type' => [
        '<Iptc4xmpExt:DigitalSourceType>http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture</Iptc4xmpExt:DigitalSourceType>',
        ['digital_source_type' => 'digitalCapture'],
    ],
    'AI system' => [
        '<Iptc4xmpExt:AISystemUsed>Example Image</Iptc4xmpExt:AISystemUsed><Iptc4xmpExt:AISystemVersionUsed>3.1</Iptc4xmpExt:AISystemVersionUsed>',
        ['ai_system' => 'Example Image', 'ai_system_version' => '3.1'],
    ],
    'date taken' => ['<photoshop:DateCreated>2026-05-04T10:30:00-05:00</photoshop:DateCreated>', ['date_taken' => '2026-05-04']],
    'date taken, camera property' => ['<exif:DateTimeOriginal>2026-05-04T10:30:00</exif:DateTimeOriginal>', ['date_taken' => '2026-05-04']],
    'place' => [
        '<photoshop:City>Little Rock</photoshop:City><photoshop:State>Arkansas</photoshop:State><photoshop:Country>United States</photoshop:Country>',
        ['city' => 'Little Rock', 'state' => 'Arkansas', 'country' => 'United States'],
    ],
    'place, newer property first' => [
        '<photoshop:City>Lowell</photoshop:City><Iptc4xmpExt:LocationCreated><rdf:Bag><rdf:li rdf:parseType="Resource"><Iptc4xmpExt:City>Little Rock</Iptc4xmpExt:City><Iptc4xmpExt:ProvinceState>Arkansas</Iptc4xmpExt:ProvinceState><Iptc4xmpExt:CountryName>United States</Iptc4xmpExt:CountryName></rdf:li></rdf:Bag></Iptc4xmpExt:LocationCreated>',
        ['city' => 'Little Rock', 'state' => 'Arkansas', 'country' => 'United States'],
    ],
    'coordinates' => [
        '<exif:GPSLatitude>34,45.0N</exif:GPSLatitude><exif:GPSLongitude>92,19,30W</exif:GPSLongitude>',
        ['coordinates' => '34.750000, -92.325000'],
    ],
    'keywords and names shown' => [
        Files::xmpList('dc:subject', ['garden', 'Rose', 'rose'])
            .Files::xmpText('Iptc4xmpExt:Event', 'Spring Fair')
            .Files::xmpList('Iptc4xmpExt:OrganisationInImageName', ['Example Club'])
            .'<Iptc4xmpExt:ProductInImage><rdf:Bag><rdf:li rdf:parseType="Resource">'.Files::xmpText('Iptc4xmpExt:ProductName', 'Trowel').'</rdf:li></rdf:Bag></Iptc4xmpExt:ProductInImage>',
        ['keywords' => ['garden', 'Rose', 'Spring Fair', 'Example Club', 'Trowel']],
    ],
    'stock photo number' => ['<plus:ImageSupplierImageID>EX-1</plus:ImageSupplierImageID>', ['stock_photo_number' => 'EX-1']],
    'stock photo number, Getty property' => ['<GettyImagesGIFT:AssetID>EX-2</GettyImagesGIFT:AssetID>', ['stock_photo_number' => 'EX-2']],
    'a leap day' => ['<photoshop:DateCreated>2024-02-29</photoshop:DateCreated>', ['date_taken' => '2024-02-29']],
    'a place that is not in a list' => [
        '<Iptc4xmpExt:LocationCreated rdf:parseType="Resource"><Iptc4xmpExt:City>Little Rock</Iptc4xmpExt:City></Iptc4xmpExt:LocationCreated>',
        ['city' => 'Little Rock'],
    ],
    'a place after plain text' => [
        '<Iptc4xmpExt:LocationCreated><rdf:Bag><rdf:li>Somewhere</rdf:li><rdf:li rdf:parseType="Resource"><Iptc4xmpExt:City>Little Rock</Iptc4xmpExt:City></rdf:li></rdf:Bag></Iptc4xmpExt:LocationCreated>',
        ['city' => 'Little Rock'],
    ],
    'coordinates south and west, in small letters' => [
        '<exif:GPSLatitude>34,45.0s</exif:GPSLatitude><exif:GPSLongitude>92,30.0w</exif:GPSLongitude>',
        ['coordinates' => '-34.750000, -92.500000'],
    ],
    'coordinates at the limits' => [
        '<exif:GPSLatitude>90,0.0N</exif:GPSLatitude><exif:GPSLongitude>180,0.0E</exif:GPSLongitude>',
        ['coordinates' => '90.000000, 180.000000'],
    ],
    'coordinates on the equator' => [
        '<exif:GPSLatitude>0,0.0N</exif:GPSLatitude><exif:GPSLongitude>10,0.0E</exif:GPSLongitude>',
        ['coordinates' => '0.000000, 10.000000'],
    ],
    'people shown' => [
        Files::xmpList('Iptc4xmpExt:PersonInImage', ['Ann Example'])
            .'<Iptc4xmpExt:PersonInImageWDetails><rdf:Bag><rdf:li rdf:parseType="Resource">'.Files::xmpText('Iptc4xmpExt:PersonName', 'Bo Sample').'</rdf:li></rdf:Bag></Iptc4xmpExt:PersonInImageWDetails>',
        ['people_shown' => ['Ann Example', 'Bo Sample']],
    ],
    'ages and ethnicity' => [
        Files::xmpList('Iptc4xmpExt:ModelAge', ['34', '9'])
            .'<Iptc4xmpExt:AddlModelInfo>Example facts</Iptc4xmpExt:AddlModelInfo>'
            .'<plus:MinorModelAgeDisclosure>http://ns.useplus.org/ldf/vocab/AG-U14</plus:MinorModelAgeDisclosure>',
        ['model_ages' => ['34', '9'], 'model_information' => 'Example facts', 'minor_age' => 'AG-U14'],
    ],
    'releases' => [
        '<plus:ModelReleaseStatus>http://ns.useplus.org/ldf/vocab/MR-UMR</plus:ModelReleaseStatus>'
            .Files::xmpList('plus:ModelReleaseID', ['M-1', 'M-2'])
            .'<plus:PropertyReleaseStatus>http://ns.useplus.org/ldf/vocab/PR-LPR</plus:PropertyReleaseStatus>'
            .Files::xmpList('plus:PropertyReleaseID', ['P-1']),
        [
            'model_release_status' => 'MR-UMR',
            'model_release_numbers' => ['M-1', 'M-2'],
            'property_release_status' => 'PR-LPR',
            'property_release_numbers' => ['P-1'],
        ],
    ],
    'artwork' => [
        '<Iptc4xmpExt:ArtworkOrObject><rdf:Bag><rdf:li rdf:parseType="Resource">'
            .Files::xmpText('Iptc4xmpExt:AOTitle', 'Untitled Blue')
            .'<Iptc4xmpExt:AOCreator><rdf:Seq><rdf:li>Cy Painter</rdf:li></rdf:Seq></Iptc4xmpExt:AOCreator>'
            .'<Iptc4xmpExt:AOCopyrightNotice>(c) Cy Painter</Iptc4xmpExt:AOCopyrightNotice>'
            .'</rdf:li></rdf:Bag></Iptc4xmpExt:ArtworkOrObject>',
        ['artwork' => [['title' => 'Untitled Blue', 'artist' => 'Cy Painter', 'copyright' => '(c) Cy Painter']]],
    ],
    'artwork with only a title, after one with no details' => [
        '<Iptc4xmpExt:ArtworkOrObject><rdf:Bag><rdf:li rdf:parseType="Resource"><Iptc4xmpExt:AOSource>Example Museum</Iptc4xmpExt:AOSource></rdf:li>'
            .'<rdf:li rdf:parseType="Resource">'.Files::xmpText('Iptc4xmpExt:AOTitle', 'Untitled Blue').'</rdf:li></rdf:Bag></Iptc4xmpExt:ArtworkOrObject>',
        ['artwork' => [['title' => 'Untitled Blue']]],
    ],
]);

it('reads details written as attributes and under other prefixes', function () {
    $xmp = str_replace('photoshop:', 'ps:', str_replace(
        'xmlns:photoshop',
        'xmlns:ps',
        Files::xmp('', 'photoshop:Headline="Garden opens" photoshop:City="Little Rock"')
    ));

    expect(embeddedDetails($xmp))->toBe(['city' => 'Little Rock', 'headline' => 'Garden opens']);
});

it('reads a packet with padding around it and line breaks between its elements', function () {
    $xmp = Files::xmp(Files::xmpText('dc:title', 'Rose garden').Files::xmpList('dc:creator', ['Ann Example', 'Bo Sample']));

    expect(embeddedDetails("\0 \r\n\t".str_replace('><', ">\n  <", $xmp)."\0\0"))
        ->toBe(['title' => 'Rose garden', 'creators' => ['Ann Example', 'Bo Sample']]);
});

it('prefers the default language, then English, then the first', function (string $items, string $expected) {
    expect(embeddedDetails(Files::xmp("<dc:title><rdf:Alt>{$items}</rdf:Alt></dc:title>")))->toBe(['title' => $expected]);
})->with([
    ['<rdf:li xml:lang="es">Rosas</rdf:li><rdf:li xml:lang="x-default">Roses</rdf:li>', 'Roses'],
    ['<rdf:li xml:lang="es">Rosas</rdf:li><rdf:li xml:lang="en-US">Roses</rdf:li>', 'Roses'],
    ['<rdf:li xml:lang="x-default"> </rdf:li><rdf:li xml:lang="es">Rosas</rdf:li>', 'Rosas'],
    ['<rdf:li xml:lang="es">Rosas</rdf:li><rdf:li xml:lang="X-Default">Roses</rdf:li>', 'Roses'],
    ['<rdf:li xml:lang="en-US">Roses</rdf:li><rdf:li xml:lang="en-GB">Red roses</rdf:li>', 'Roses'],
]);

it('reads the details from IPTC', function () {
    expect(embeddedDetails(iptc: Files::iptc([
        5 => 'Rose garden',
        25 => ['garden', 'rose'],
        55 => '20260504',
        80 => ['Ann Example', 'Bo Sample'],
        90 => 'Little Rock',
        95 => 'Arkansas',
        101 => 'United States',
        105 => 'Garden opens',
        110 => 'Example Photos',
        115 => 'Example Archive',
        116 => '(c) 2026 Example',
        120 => 'Roses in bloom.',
        // The job title and the job number, which are not copied
        85 => 'Staff photographer',
        103 => 'JOB-9',
    ])))->toEqual([
        'title' => 'Rose garden',
        'headline' => 'Garden opens',
        'description' => 'Roses in bloom.',
        'creators' => ['Ann Example', 'Bo Sample'],
        'credit_line' => 'Example Photos',
        'source' => 'Example Archive',
        'copyright_notice' => '(c) 2026 Example',
        'date_taken' => '2026-05-04',
        'city' => 'Little Rock',
        'state' => 'Arkansas',
        'country' => 'United States',
        'keywords' => ['garden', 'rose'],
    ]);
});

it('reads the details from EXIF', function () {
    expect(embeddedDetails(exif: Files::exif(
        [0x010E => 'Roses in bloom.', 0x010F => 'Example Cameras', 0x013B => 'Ann Example; Bo Sample', 0x8298 => '(c) 2026 Example'],
        '2026:05:04 10:30:00',
        ['N', [[34, 1], [45, 1], [0, 1]], 'W', [[92, 1], [1950, 100], [0, 1]]]
    )))->toEqual([
        'description' => 'Roses in bloom.',
        'creators' => ['Ann Example', 'Bo Sample'],
        'copyright_notice' => '(c) 2026 Example',
        'date_taken' => '2026-05-04',
        'coordinates' => '34.750000, -92.325000',
    ]);
});

it('prefers XMP, then IPTC, then EXIF, and passes over spaces', function () {
    $exif = Files::exif([0x010E => 'From EXIF', 0x013B => 'From EXIF', 0x8298 => 'From EXIF']);
    $iptc = Files::iptc([80 => 'From IPTC', 116 => 'From IPTC', 120 => '   ']);
    $xmp = Files::xmp(Files::xmpText('dc:rights', 'From XMP').Files::xmpList('dc:creator', [' ']));

    expect(embeddedDetails($xmp, $iptc, $exif))->toEqual([
        'copyright_notice' => 'From XMP',
        'creators' => ['From IPTC'],
        'description' => 'From EXIF',
    ]);
});

it('takes the place from one block', function () {
    $xmp = Files::xmp('<photoshop:City>Lowell</photoshop:City>');

    expect(embeddedDetails($xmp, Files::iptc([90 => 'Little Rock', 95 => 'Texas'])))->toBe(['city' => 'Lowell']);
});

it('leaves out the other place when XMP names only a country', function () {
    $xmp = Files::xmp('<photoshop:Country>Canada</photoshop:Country>');

    expect(embeddedDetails($xmp, Files::iptc([90 => 'Little Rock'])))->toBe(['country' => 'Canada']);
});

it('takes the place from IPTC when XMP has other details but no place', function () {
    $xmp = Files::xmp(Files::xmpText('dc:title', 'Rose garden'));

    expect(embeddedDetails($xmp, Files::iptc([90 => 'Little Rock'])))->toBe(['title' => 'Rose garden', 'city' => 'Little Rock']);
});

it('reads older text as Windows-1252', function () {
    expect(embeddedDetails(iptc: Files::iptc([80 => "Jos\xE9 Example"])))->toBe(['creators' => ['José Example']]);
});

it('leaves out a description the camera wrote', function (string $description) {
    expect(embeddedDetails(exif: Files::exif([0x010E => $description])))->toBe([]);
})->with(['OLYMPUS DIGITAL CAMERA', 'KONICA MINOLTA DIGITAL CAMERA', 'SONY DSC', 'Exif_JPEG_PICTURE']);

it('leaves out a value that cannot be right', function (string $property) {
    expect(embeddedDetails(Files::xmp($property)))->toBe([]);
})->with([
    'a year alone' => ['<photoshop:DateCreated>2026</photoshop:DateCreated>'],
    'a day that does not exist' => ['<photoshop:DateCreated>2026-02-30</photoshop:DateCreated>'],
    'an unset clock' => ['<photoshop:DateCreated>0000-00-00</photoshop:DateCreated>'],
    'a month that does not exist' => ['<photoshop:DateCreated>2026-13-05</photoshop:DateCreated>'],
    'a text that is only spaces' => [Files::xmpText('dc:title', ' ')],
    'a kind of value this does not read' => ['<photoshop:City rdf:parseType="Resource"><rdf:value>Little Rock</rdf:value></photoshop:City>'],
    'a link that is not to a web page' => ['<xmpRights:WebStatement>ftp://example.com/license</xmpRights:WebStatement>'],
    'a broken link' => ['<xmpRights:WebStatement>https://exam ple.com/license</xmpRights:WebStatement>'],
    'a script link' => ['<xmpRights:WebStatement>javascript:alert(1)</xmpRights:WebStatement>'],
    'a latitude alone' => ['<exif:GPSLatitude>34,45.0N</exif:GPSLatitude>'],
    'an unknown position' => ['<exif:GPSLatitude>0,0.0N</exif:GPSLatitude><exif:GPSLongitude>0,0.0E</exif:GPSLongitude>'],
    'a position just past the pole' => ['<exif:GPSLatitude>90,30.0N</exif:GPSLatitude><exif:GPSLongitude>10,0.0E</exif:GPSLongitude>'],
    'a position just past the last meridian' => ['<exif:GPSLatitude>10,0.0N</exif:GPSLatitude><exif:GPSLongitude>180,30.0E</exif:GPSLongitude>'],
    'an impossible position' => ['<exif:GPSLatitude>94,0.0N</exif:GPSLatitude><exif:GPSLongitude>10,0.0E</exif:GPSLongitude>'],
]);

it('reads an EXIF position without seconds', function () {
    $gps = ['S', [[34, 1], [90, 2]], 'E', [[92, 1], [30, 1]]];

    expect(embeddedDetails(exif: Files::exif(gps: $gps)))->toBe(['coordinates' => '-34.750000, 92.500000']);
});

it('leaves out an EXIF position that is not complete', function (?string $direction, array $latitude) {
    /** @var list<array{int, int}> $latitude */
    $gps = [$direction, $latitude, 'W', [[92, 1], [0, 1], [0, 1]]];

    expect(embeddedDetails(exif: Files::exif(gps: $gps)))->toBe([]);
})->with([
    'fractions over zero' => ['N', [[0, 0], [0, 0], [0, 0]]],
    'no direction' => [null, [[34, 1], [45, 1], [0, 1]]],
    'an empty direction' => ['', [[34, 1], [45, 1], [0, 1]]],
    'a blank direction' => [' ', [[34, 1], [45, 1], [0, 1]]],
]);

it('reads nothing from damaged blocks', function () {
    expect(embeddedDetails('<x:xmpmeta><broken', "\x1C\x02", "MM\0*\0\0\xFF\xFF"))->toBe([])
        ->and(embeddedDetails())->toBe([]);
});

it('does not expand entities', function () {
    $xmp = '<!DOCTYPE x [<!ENTITY e "expanded">]>'.Files::xmp(Files::xmpText('dc:title', '&e;'));

    expect(embeddedDetails($xmp))->toBe([]);
});
