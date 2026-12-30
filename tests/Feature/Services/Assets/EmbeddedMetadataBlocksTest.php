<?php

declare(strict_types=1);

// cspell:ignore apacket BXMP Cone Ctwo exifpacket ftyp hvc idat IEND IHDR iinf iloc infe iTXt JFIF ketpac mdat nxmp Ppack Ppacket Ptwo WAVEXMP zTXt

use App\Services\Assets\EmbeddedMetadataBlocks;
use GuzzleHttp\Psr7\Utils;
use Tests\Support\EmbeddedMetadataFiles as Files;

covers(EmbeddedMetadataBlocks::class);

// A damaged file must never be read without end, so stop a test that takes this many seconds
beforeEach(fn () => set_time_limit(20));

afterEach(fn () => set_time_limit(0));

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
        'nothing in a segment after the image data starts' => [[["\xDA", ''], ["\xE1", "{$xmp}packet"]], []],
        'nothing in a segment after the end' => [[["\xD9", ''], ["\xE1", "{$xmp}packet"]], []],
        'nothing right after the start of the image data' => [[], [], "\xFF\xDA\xFF\xE1".pack('n', 37)."{$xmp}packet"],
        'nothing right after the end' => [[], [], "\xFF\xD9\xFF\xE1".pack('n', 37)."{$xmp}packet"],
        'nothing of the resources after the IPTC block' => [
            [["\xED", $photoshop.$iptc.embeddedResource("\x04\x05", 'data')]], ['iptc' => "\x1C\x02IPTC"],
        ],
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
        'a packet with a null byte in it' => [[['iTXt', "XML:com.adobe.xmp\0\0\0\0\0pack\0et"]], ['xmp' => "pack\0et"]],
        'no packet that is cut short' => [[['iTXt', "XML:com.adobe.xmp\0\0\0short"]], []],
        'the rest after a text that is no profile' => [
            [['tEXt', "Raw profile type xmp\0\nxmp\n4\nnot hex"], ['eXIf', 'exif']], ['exif' => 'exif'],
        ],
        'the rest after a text with half a byte' => [
            [['tEXt', "Raw profile type xmp\0\nxmp\n2\n616"], ['eXIf', 'exif']], ['exif' => 'exif'],
        ],
        'no text with half a byte' => [[['tEXt', "Raw profile type xmp\0\nxmp\n2\n616"]], []],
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
    'the first of two' => ["GIF89a\x21\xFF\x0BXMP DataXMPone\x01\xFF\xFE\xFD\x21\xFF\x0BXMP DataXMPtwo\x01\xFF\xFE\xFD", 'one'],
    'of several lines' => ["GIF89a\x21\xFF\x0BXMP DataXMPpack\net\x01\xFF\xFE\xFD", "pack\net"],
    'cut short' => ["GIF89a\x21\xFF\x0BXMP DataXMPpacket", null],
    'without its header' => ["GIF89apacket\x01\xFF\xFE\xFD", null],
]);

it('searches the first 32 MB of a GIF', function () {
    $packet = "\x21\xFF\x0BXMP DataXMPpacket\x01\xFF\xFE\xFD";
    $before = str_pad('GIF89a', 32 * 1024 * 1024 - strlen($packet), 'x');

    expect(embeddedBlocks($before.$packet)->xmp)->toBe('packet')
        ->and(embeddedBlocks("{$before}x{$packet}")->xmp)->toBeNull();
});

/**
 * An AVIF box.
 */
function embeddedBox(string $type, string $data): string
{
    return pack('N', strlen($data) + 8).$type.$data;
}

/**
 * An AVIF whose `meta` box follows its data.
 *
 * @param  string  $items  The contents of the `iinf` box.
 * @param  string  $locations  The contents of the `iloc` box.
 * @param  string  $beside  The contents of the `idat` box.
 * @param  string  $data  The data outside the `meta` box, which starts at offset 16 of the file.
 */
function embeddedAvif(string $items, string $locations, string $beside = '', string $data = "\0\0\0\2..exifpacket"): string
{
    return embeddedBox('ftyp', '').embeddedBox('mdat', $data)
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
    $half = 4 * 1024 * 1024;

    return array_map(fn (array $case): array => [embeddedAvif($case[0], $case[1], ...\array_slice($case, 3)), new EmbeddedMetadataBlocks(...$case[2])], [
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
        'an item in two parts beside its description' => [
            $packet, "\1\0\0\0{$sizes}".pack('n', 1).pack('nnnnNNNN', 7, 1, 0, 2, 2, 3, 5, 3), ['xmp' => 'inside'], '..inside..',
        ],
        'numbers of one byte' => [
            $packet, "\1\0\0\0\x11\x11".pack('n', 1).pack('nnnCnCCC', 7, 0, 0, 20, 1, 9, 6, 6), ['xmp' => 'packet'],
        ],
        'no offset but the shared starting point' => [
            $packet, "\0\0\0\0\x04\x40".pack('n', 1).pack('nnNnN', 7, 0, 26, 1, 6), ['xmp' => 'packet'],
        ],
        'an offset too large for PHP' => [
            $packet, "\1\0\0\0\x84\0".pack('n', 1).pack('nnnnJN', 7, 1, 0, 1, -1, 6), [], 'packet',
        ],
        'no lengths' => [$packet, "\0\0\0\0\x40\0".pack('n', 1).pack('nnnN', 7, 0, 1, 26), []],
        'a list of locations that is cut short' => [$packet, "\0\0\0\0{$sizes}".pack('n', 2).pack('nnnNN', 7, 0, 1, 26, 6), []],
        'an item whose parts reach the limit' => [
            $packet, "\0\0\0\0{$sizes}".pack('n', 1).pack('nnnNNNN', 7, 0, 2, 16, $half, 16, $half), ['xmp' => str_repeat('x', 2 * $half)], '', str_repeat('x', $half),
        ],
        'an item whose parts pass the limit' => [
            $packet, "\0\0\0\0{$sizes}".pack('n', 1).pack('nnnNNNN', 7, 0, 2, 16, $half, 16, $half + 1), [], '', str_repeat('x', $half + 1),
        ],
        'an item with no location, then one that has it' => [
            $list($entry(8, $mime), $entry(7, $mime)), "\0\0\0\0{$sizes}".pack('n', 1).pack('nnnNN', 7, 0, 1, 26, 6), ['xmp' => 'packet'],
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
            $list(pack('N', 7)."inf\0".substr($entry(7, $mime), 1)), "\0\0\0\0{$sizes}".pack('n', 1).pack('nnnNN', 7, 0, 1, 26, 6), [],
        ],
    ]);
});

/**
 * An AVIF `meta` box with a packet beside its description.
 *
 * @param  string  $further  Boxes to put before the others.
 * @param  int  $length  How long the packet is said to be.
 * @param  string  $after  Boxes to put after the others.
 */
function embeddedMetaBox(string $further = '', int $length = 6, string $after = ''): string
{
    $items = "\0\0\0\0\0\1".embeddedBox('infe', "\2\0\0\0\0\7\0\0mime\0application/rdf+xml\0");

    return embeddedBox('meta', "\0\0\0\0{$further}".embeddedBox('iinf', $items)
        .embeddedBox('iloc', "\1\0\0\0\x44\0\0\1".pack('nnnnNN', 7, 1, 0, 1, 0, $length)).embeddedBox('idat', 'packet').$after);
}

it('finds the description of an AVIF among its outermost boxes', function (string $rest, ?string $xmp) {
    expect(embeddedBlocks(embeddedBox('ftyp', 'avif').$rest)->xmp)->toBe($xmp);
})->with(function (): array {
    // How much a box can hold before its `meta` box passes the limit
    $room = 8 * 1024 * 1024 + 8 - strlen(embeddedMetaBox(embeddedBox('free', '')));

    return [
        'after a box with a long length' => [pack('N', 1).'mdat'.pack('J', 20).'data'.embeddedMetaBox(), 'packet'],
        'after an empty box' => [embeddedBox('free', '').embeddedMetaBox(), 'packet'],
        'with an empty box inside' => [embeddedMetaBox(embeddedBox('free', '')), 'packet'],
        'with nothing from the next box' => [embeddedMetaBox('', 20, embeddedBox('free', 'other')), 'packet'],
        'at the limit' => [embeddedMetaBox(embeddedBox('free', str_repeat('x', $room))), 'packet'],
        'not past the limit' => [embeddedMetaBox(embeddedBox('free', str_repeat('x', $room + 1))), null],
        'not after one that runs to the end of the file' => [pack('N', 0).'mdat'.embeddedMetaBox(), null],
        'not after one shorter than its header' => [pack('N', 7)."fre\0".substr(embeddedMetaBox(), 1), null],
        'not without the list of items' => [embeddedBox('meta', "\0\0\0\0".embeddedBox('idat', 'packet')), null],
    ];
});
