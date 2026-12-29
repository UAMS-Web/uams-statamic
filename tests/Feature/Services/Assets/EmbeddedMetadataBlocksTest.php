<?php

declare(strict_types=1);

// cspell:ignore apacket BXMP Cone Ctwo exifpacket ftyp hvc idat IEND IHDR iinf iloc infe iTXt JFIF ketpac mdat nxmp Ppacket WAVEXMP zTXt

use App\Services\Assets\EmbeddedMetadataBlocks;
use GuzzleHttp\Psr7\Utils;
use Tests\Support\EmbeddedMetadataFiles as Files;

covers(EmbeddedMetadataBlocks::class);

/**
 * Read the blocks from a file with the given contents.
 */
function embeddedBlocks(string $contents): EmbeddedMetadataBlocks
{
    $file = Utils::tryFopen('php://memory', 'w+b');
    fwrite($file, $contents);

    return EmbeddedMetadataBlocks::fromStream($file);
}

it('reads the blocks a format can hold', function (string $format, bool $holdsIptc, bool $holdsExif) {
    $xmp = Files::xmp(Files::xmpText('dc:title', 'A title'));
    $iptc = Files::iptc([5 => 'A title', 25 => ['one', 'three']]);
    $exif = Files::exif([0x010E => 'A description']);

    $blocks = embeddedBlocks(Files::build($format, $xmp, $iptc, $exif));

    expect($blocks->xmp)->toBe($xmp)
        ->and($blocks->iptc)->toBe($holdsIptc ? $iptc : null)
        ->and($blocks->exif)->toBe($holdsExif ? $exif : null);
})->with([
    ['jpeg', true, true],
    ['png', true, true],
    ['webp', false, true],
    ['avif', false, true],
    ['gif', false, false],
]);

it('reads the blocks an AVIF holds beside their description', function () {
    $xmp = Files::xmp(Files::xmpText('dc:title', 'A title'));
    $exif = Files::exif([0x010E => 'A description']);

    expect(embeddedBlocks(Files::avif($xmp, $exif, true)))
        ->toEqual(new EmbeddedMetadataBlocks($xmp, null, $exif));
});

it('reads the blocks a PNG holds as text', function () {
    $xmp = Files::xmp(Files::xmpText('dc:title', 'A title'));
    $exif = Files::exif([0x010E => 'A description']);
    $png = Files::png();
    $chunk = fn (string $name, string $block): string => Files::pngChunk(
        'tEXt',
        "Raw profile type {$name}\0".Files::rawProfile($name, $block)
    );

    $blocks = embeddedBlocks(
        substr($png, 0, -12)
        .$chunk('APP1', "http://ns.adobe.com/xap/1.0/\0{$xmp}")
        .$chunk('exif', "Exif\0\0{$exif}")
        .substr($png, -12)
    );

    expect($blocks->xmp)->toBe($xmp)->and($blocks->exif)->toBe($exif);
});

it('reads a compressed XMP packet in a PNG', function () {
    $xmp = Files::xmp(Files::xmpText('dc:title', 'A title'));
    $png = Files::png();
    $chunk = Files::pngChunk('iTXt', "XML:com.adobe.xmp\0\1\0\0\0".gzcompress($xmp));

    expect(embeddedBlocks(substr($png, 0, -12).$chunk.substr($png, -12))->xmp)->toBe($xmp);
});

it('leaves out a block that expands past the limit', function () {
    $png = Files::png();
    $chunk = Files::pngChunk('iTXt', "XML:com.adobe.xmp\0\1\0\0\0".gzcompress(str_repeat(' x', 5 * 1024 * 1024)));

    expect(embeddedBlocks(substr($png, 0, -12).$chunk.substr($png, -12))->xmp)->toBeNull();
});

it('finds nothing in an image without blocks', function (string $contents) {
    expect(embeddedBlocks($contents))->toEqual(new EmbeddedMetadataBlocks);
})->with([
    'JPEG' => fn () => Files::jpeg(),
    'PNG' => fn () => Files::png(),
    'WebP' => fn () => Files::webp(),
    'AVIF' => fn () => Files::avif(),
    'another kind of file' => '%PDF-1.7',
    'an empty file' => '',
]);

it('survives a file cut off at any point', function (string $format) {
    $xmp = Files::xmp(Files::xmpText('dc:title', 'A title'));
    $contents = Files::build($format, $xmp, Files::iptc([5 => 'A title']), Files::exif([0x010E => 'A description']));

    // Step through the file, since every length field is a different way to run past the end
    foreach (range(1, strlen($contents) - 1, 7) as $length) {
        expect(embeddedBlocks(substr($contents, 0, $length))->xmp)->toBeIn([null, $xmp]);
    }
})->with(['jpeg', 'png', 'webp', 'avif', 'gif']);

it('keeps the blocks read before the damage', function () {
    $exif = Files::exif([0x010E => 'A description']);
    $contents = Files::jpeg(Files::xmp(''), null, $exif);

    // Cut the file inside the second block
    $blocks = embeddedBlocks(substr($contents, 0, strlen($exif) + 60));

    expect($blocks->exif)->toBe($exif)->and($blocks->xmp)->toBeNull();
});

/**
 * One Photoshop resource.
 */
function embeddedResource(string $id, string $data, string $name = ''): string
{
    $label = chr(strlen($name)).$name;

    return "8BIM{$id}{$label}".(strlen($label) % 2 === 1 ? "\0" : '')
        .pack('N', strlen($data)).$data.(strlen($data) % 2 === 1 ? "\0" : '');
}

/**
 * A JPEG with the given segments.
 *
 * @param  list<array{string, string}>  $parts  Each segment's marker and data.
 */
function embeddedJpeg(array $parts, string $end = "\xFF\xD9"): string
{
    $segments = array_map(fn (array $part): string => "\xFF{$part[0]}".pack('n', strlen($part[1]) + 2).$part[1], $parts);

    return "\xFF\xD8".implode('', $segments).$end;
}

it('reads a JPEG segment by segment', function (string $contents, EmbeddedMetadataBlocks $expected) {
    expect(embeddedBlocks($contents))->toEqual($expected);
})->with(function (): array {
    $xmp = "http://ns.adobe.com/xap/1.0/\0";
    $photoshop = "Photoshop 3.0\0";
    $iptc = embeddedResource("\x04\x04", "\x1C\x02IPTC");

    return array_map(fn (array $case): array => [embeddedJpeg($case[0], $case[2] ?? "\xFF\xD9"), new EmbeddedMetadataBlocks(...$case[1])], [
        'fill bytes before a marker' => [[["\xFF\xFF\xE1", "{$xmp}packet"]], ['xmp' => 'packet']],
        'other segments first, one of them empty' => [
            [["\xE0", 'JFIF'], ["\xE1", ''], ["\xE1", 'other'], ["\xED", 'other'], ["\xE1", "Exif\0\0exif"]], ['exif' => 'exif'],
        ],
        'the first block of each kind' => [
            [["\xE1", "Exif\0\0one"], ["\xE1", "{$xmp}one"], ["\xE1", "Exif\0\0two"], ["\xE1", "{$xmp}two"]], ['xmp' => 'one', 'exif' => 'one'],
        ],
        'resources that run over two segments' => [
            [["\xED", $photoshop.substr($iptc, 0, 9)], ["\xED", $photoshop.substr($iptc, 9)]], ['iptc' => "\x1C\x02IPTC"],
        ],
        'a repeated header' => [[["\xED", $photoshop.$photoshop.$iptc]], ['iptc' => "\x1C\x02IPTC"]],
        'an IPTC block with no list' => [[["\xED", "{$photoshop}\x1C\x02IPTC"]], ['iptc' => "\x1C\x02IPTC"]],
        'other resources first, with names and contents of odd and even length' => [
            [["\xED", $photoshop.embeddedResource("\x04\x05", 'odd', 'ab').embeddedResource("\x04\x06", 'even', 'abc').$iptc]],
            ['iptc' => "\x1C\x02IPTC"],
        ],
        'a list without the IPTC block' => [[["\xED", $photoshop.embeddedResource("\x04\x05", 'data')]], []],
        'nothing past the start of the image data' => [[["\xDA", ''], ["\xE1", "{$xmp}packet"]], []],
        'nothing past the end' => [[["\xD9", ''], ["\xE1", "{$xmp}packet"]], []],
        'resources before the file breaks off' => [[["\xED", $photoshop.$iptc]], ['iptc' => "\x1C\x02IPTC"], "\xFF\xE1\xFF"],
    ]);
});

/**
 * A PNG with the given chunks.
 *
 * @param  list<array{string, string}>  $parts  Each chunk's type and data.
 */
function embeddedPng(array $parts): string
{
    return "\x89PNG\r\n\x1A\n".implode('', array_map(fn (array $part): string => Files::pngChunk(...$part), $parts));
}

it('reads a PNG chunk by chunk', function (string $contents, EmbeddedMetadataBlocks $expected) {
    expect(embeddedBlocks($contents))->toEqual($expected);
})->with(function (): array {
    $raw = fn (string $name, string $data): array => ['tEXt', "Raw profile type {$name}\0".Files::rawProfile($name, $data)];
    $packet = ['iTXt', "XML:com.adobe.xmp\0\0\0en\0translated\0packet"];
    $iptc = embeddedResource("\x04\x04", "\x1C\x02IPTC");
    $limit = 8 * 1024 * 1024;

    return array_map(fn (array $case): array => [embeddedPng($case[0]), new EmbeddedMetadataBlocks(...$case[1])], [
        'a packet with a language and a translated keyword' => [[['IHDR', 'data'], $packet, ['IEND', '']], ['xmp' => 'packet']],
        'a packet over the same one as text' => [[$raw('xmp', 'text'), $packet], ['xmp' => 'packet']],
        'not the text once there is a packet' => [[$packet, $raw('xmp', 'text')], ['xmp' => 'packet']],
        'compressed text' => [
            [['zTXt', "Raw profile type xmp\0\0".gzcompress(Files::rawProfile('xmp', 'packet'))]], ['xmp' => 'packet'],
        ],
        'the first of two texts' => [
            [$raw('iptc', "\x1Cone"), $raw('8bim', "\x1Ctwo"), $raw('exif', 'one'), $raw('APP1', 'two')], ['iptc' => "\x1Cone", 'exif' => 'one'],
        ],
        'the first of two packets under the shared name' => [
            [$raw('APP1', "http://ns.adobe.com/xap/1.0/\0one"), $raw('APP1', "http://ns.adobe.com/xap/1.0/\0two")], ['xmp' => 'one'],
        ],
        'the list of resources' => [[$raw('8bim', $iptc)], ['iptc' => "\x1C\x02IPTC"]],
        'a block after a damaged one' => [
            [['iTXt', "XML:com.adobe.xmp\0\1\0\0\0damaged"], ['tEXt', "Raw profile type xmp\0\nxmp\n4\nnot hex"], ['tEXt', 'none'], ['iTXt', ''], ['eXIf', 'exif']],
            ['exif' => 'exif'],
        ],
        'nothing past the end' => [[['IEND', ''], ['eXIf', 'exif']], []],
        'a block at the limit' => [[['eXIf', str_repeat('x', $limit)]], ['exif' => str_repeat('x', $limit)]],
        'no block past the limit, but the next one' => [[['eXIf', str_repeat('x', $limit + 1)], $packet], ['xmp' => 'packet']],
    ]);
});

/**
 * A WebP with the given chunks.
 *
 * @param  list<array{string, string}>  $parts  Each chunk's name and data.
 */
function embeddedWebp(array $parts): string
{
    return 'RIFF0000WEBP'.implode('', array_map(
        fn (array $part): string => $part[0].pack('V', strlen($part[1])).$part[1].(strlen($part[1]) % 2 === 1 ? "\0" : ''),
        $parts
    ));
}

it('reads a WebP chunk by chunk', function (string $contents, EmbeddedMetadataBlocks $expected) {
    expect(embeddedBlocks($contents))->toEqual($expected);
})->with(function (): array {
    $limit = 8 * 1024 * 1024;

    return array_map(fn (array $case): array => [embeddedWebp($case[0]), new EmbeddedMetadataBlocks(...$case[1])], [
        'chunks of odd length' => [[['VP8 ', 'odd'], ['EXIF', 'exif!'], ['XMP ', 'packet']], ['xmp' => 'packet', 'exif' => 'exif!']],
        'the first of two' => [[['XMP ', 'one'], ['XMP ', 'two']], ['xmp' => 'one']],
        'a block that begins with the marker of a JPEG' => [[['EXIF', "Exif\0\0exif"]], ['exif' => 'exif']],
        'a block of blanks' => [[['XMP ', "  \0"]], []],
        'a block at the limit' => [[['XMP ', str_repeat('x', $limit)]], ['xmp' => str_repeat('x', $limit)]],
        'no block past the limit, but the next one' => [[['EXIF', str_repeat('x', $limit + 1)], ['XMP ', 'packet']], ['xmp' => 'packet']],
    ]);
});

it('tells a WebP from another file in the same wrapper', function () {
    expect(embeddedBlocks('RIFF0000WAVEXMP '.pack('V', 6).'packet'))->toEqual(new EmbeddedMetadataBlocks);
});

it('reads a GIF packet only when it is whole', function (string $contents, ?string $xmp) {
    expect(embeddedBlocks($contents))->toEqual(new EmbeddedMetadataBlocks($xmp));
})->with([
    'whole' => ["GIF89a\x21\xFF\x0BXMP DataXMPpacket\x01\xFF\xFE\xFD", 'packet'],
    'with the closing bytes also before it' => ["GIF87a\x01\xFF\xFE\xFD\x21\xFF\x0BXMP DataXMPpacket\x01\xFF\xFE\xFD", 'packet'],
    'cut short' => ["GIF89a\x21\xFF\x0BXMP DataXMPpacket", null],
    'without its header' => ["GIF89apacket\x01\xFF\xFE\xFD", null],
]);

/**
 * An AVIF box.
 */
function embeddedBox(string $type, string $data): string
{
    return pack('N', strlen($data) + 8).$type.$data;
}

/**
 * An AVIF whose `meta` box follows sixteen bytes of data, which are at offset 16 of the file.
 *
 * @param  string  $items  The contents of the `iinf` box.
 * @param  string  $locations  The contents of the `iloc` box.
 * @param  string  $beside  The contents of the `idat` box.
 */
function embeddedAvif(string $items, string $locations, string $beside = ''): string
{
    return embeddedBox('ftyp', '').embeddedBox('mdat', "\0\0\0\2..exifpacket")
        .embeddedBox('meta', "\0\0\0\0".embeddedBox('iinf', $items).embeddedBox('iloc', $locations).embeddedBox('idat', $beside));
}

it('reads the lists of an AVIF in each version', function (string $contents, EmbeddedMetadataBlocks $expected) {
    expect(embeddedBlocks($contents))->toEqual($expected);
})->with(function (): array {
    $mime = "mime\0application/rdf+xml\0";
    $entry = fn (int $id, string $type): string => embeddedBox('infe', "\2\0\0\0".pack('nn', $id, 0).$type);
    $list = fn (string ...$entries): string => "\0\0\0\0".pack('n', count($entries)).implode('', $entries);

    // The version, then the sizes: offsets and lengths of four bytes
    $sizes = "\x44\0";
    $packet = $list($entry(7, $mime));

    return array_map(fn (array $case): array => [embeddedAvif($case[0], $case[1], $case[3] ?? ''), new EmbeddedMetadataBlocks(...$case[2])], [
        'version 0' => [
            $list($entry(1, "hvc1\0"), $entry(2, "Exif\0"), $entry(7, $mime)),
            "\0\0\0\0{$sizes}".pack('n', 2).pack('nnnNN', 2, 0, 1, 16, 10).pack('nnnNN', 7, 0, 1, 26, 6),
            ['xmp' => 'packet', 'exif' => 'exif'],
        ],
        'version 1, with an index' => [
            $packet, "\1\0\0\0\x44\x04".pack('n', 1).pack('nnnnNNN', 7, 0, 0, 1, 9, 26, 6), ['xmp' => 'packet'],
        ],
        'version 0, whose index size means nothing' => [
            $packet, "\0\0\0\0\x44\x04".pack('n', 1).pack('nnnNN', 7, 0, 1, 26, 6), ['xmp' => 'packet'],
        ],
        'long lists and numbers' => [
            "\1\0\0\0".pack('N', 1).embeddedBox('infe', "\3\0\0\0".pack('Nn', 70000, 0).$mime),
            "\2\0\0\0{$sizes}".pack('N', 1).pack('NnnnNN', 70000, 0, 0, 1, 26, 6), ['xmp' => 'packet'],
        ],
        'a shared starting point' => [
            $packet, "\0\0\0\0\x44\x40".pack('n', 1).pack('nnNnNN', 7, 0, 20, 1, 6, 6), ['xmp' => 'packet'],
        ],
        'an item in two parts, in either order' => [
            $packet, "\0\0\0\0{$sizes}".pack('n', 1).pack('nnnNNNN', 7, 0, 2, 29, 3, 26, 3), ['xmp' => 'ketpac'],
        ],
        'an item beside its description' => [
            $packet, "\1\0\0\0{$sizes}".pack('n', 1).pack('nnnnNN', 7, 1, 0, 1, 2, 6), ['xmp' => 'inside'], '..inside..',
        ],
        'the first of two items' => [
            $list($entry(7, $mime), $entry(8, $mime)),
            "\0\0\0\0{$sizes}".pack('n', 2).pack('nnnNN', 7, 0, 1, 26, 6).pack('nnnNN', 8, 0, 1, 22, 4), ['xmp' => 'packet'],
        ],
        'an item past the limit, then one that is not' => [
            $list($entry(7, $mime), $entry(8, $mime)),
            "\0\0\0\0{$sizes}".pack('n', 2).pack('nnnNN', 7, 0, 1, 16, 8 * 1024 * 1024 + 1).pack('nnnNN', 8, 0, 1, 26, 6), ['xmp' => 'packet'],
        ],
        'an item with no location' => [$packet, "\0\0\0\0{$sizes}".pack('n', 0), []],
        'a text item that is no packet' => [
            $list($entry(7, "mime\0text/plain\0")), "\0\0\0\0{$sizes}".pack('n', 1).pack('nnnNN', 7, 0, 1, 26, 6), [],
        ],
        'an entry too short to be one' => [
            $list(pack('N', 7).'infe', $entry(7, $mime)), "\0\0\0\0{$sizes}".pack('n', 1).pack('nnnNN', 7, 0, 1, 26, 6), [],
        ],
    ]);
});

it('finds the description of an AVIF among its outermost boxes', function (string $before, ?string $xmp) {
    $items = "\0\0\0\0\0\1".embeddedBox('infe', "\2\0\0\0\0\7\0\0mime\0application/rdf+xml\0");
    $meta = "\0\0\0\0".embeddedBox('iinf', $items)
        .embeddedBox('iloc', "\1\0\0\0\x44\0\0\1".pack('nnnnNN', 7, 1, 0, 1, 0, 6)).embeddedBox('idat', 'packet');

    expect(embeddedBlocks(embeddedBox('ftyp', 'avif').$before.embeddedBox('meta', $meta))->xmp)->toBe($xmp);
})->with([
    'after a box with a long length' => [pack('N', 1).'mdat'.pack('J', 20).'data', 'packet'],
    'after an empty box' => [pack('N', 8).'free', 'packet'],
    'not after one that runs to the end of the file' => [pack('N', 0).'mdat', null],
]);
