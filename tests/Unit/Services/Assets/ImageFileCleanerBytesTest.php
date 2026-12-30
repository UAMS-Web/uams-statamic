<?php

declare(strict_types=1);

// cspell:ignore BANIMEXTS BNETSCAPE BXMP JFIF RIFX Ysmore pictur sixcol ALPH ANIM ANMF ANIMEXTS ICCP IDAT IEND IHDR JFXX PLTE VP8X XMPP acTL bKGD cHRM cICP cLLI eXIf fcTL fdAT gAMA hIST iCCP iTXt mDCV pHYs sBIT sPLT sRGB tEXt tIME tRNS zTXt

use App\Services\Assets\AvifFileCleaner;
use App\Services\Assets\ImageFileCleaner;
use Illuminate\Filesystem\Filesystem;
use Tests\Support\TestLimits;
use Tests\Support\TestWarnings;

covers(ImageFileCleaner::class);

/**
 * Tests that build a file from its parts and compare the result byte for byte. The pictures in
 * them are stand-ins, since the cleaner never decodes one. `ImageFileCleanerTest` tests it on
 * files that programs can open.
 *
 * They start no app, which would take far longer than the tests themselves. The tests of the tests
 * run them hundreds of times, and must end within the time GitHub allows.
 *
 * @command  php artisan test --compact tests/Unit/Services/Assets/ImageFileCleanerBytesTest.php
 */
beforeEach(function (): void {
    $this->directory = sys_get_temp_dir().'/image-cleaner-bytes-'.uniqid();
    (new Filesystem)->ensureDirectoryExists($this->directory);
    TestLimits::apply();
    TestWarnings::refuse();
});

afterEach(function (): void {
    TestWarnings::restore();
    TestLimits::restore();
    (new Filesystem)->deleteDirectory($this->directory);
});

/**
 * Clean a file whose bytes are given, and return the result in readable form.
 */
function cleanerBytesResult(string $directory, string $bytes, ?string $xmp = null, int $orientation = 1): string
{
    (new Filesystem)->put("{$directory}/given", $bytes);
    (new ImageFileCleaner(new AvifFileCleaner))->clean("{$directory}/given", "{$directory}/result", $xmp, $orientation);

    return bin2hex((new Filesystem)->get("{$directory}/result"));
}

/**
 * Build a segment of a JPEG.
 */
function cleanerBytesSegment(int $marker, string $data): string
{
    return "\xFF".chr($marker).pack('n', strlen($data) + 2).$data;
}

/**
 * Build a chunk of a PNG.
 */
function cleanerBytesChunk(string $name, string $data): string
{
    return pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));
}

/**
 * Build a chunk of a WebP, with the byte that pads an odd length.
 */
function cleanerBytesPiece(string $name, string $data): string
{
    return $name.pack('V', strlen($data)).$data.str_repeat("\0", strlen($data) % 2);
}

/**
 * Build a WebP around its chunks.
 */
function cleanerBytesWebp(string ...$pieces): string
{
    return 'RIFF'.pack('V', strlen(implode('', $pieces)) + 4).'WEBP'.implode('', $pieces);
}

/**
 * An EXIF block that holds the orientation alone.
 */
function cleanerBytesExif(int $orientation): string
{
    return "MM\0*\0\0\0\x08\0\1\x01\x12\0\3\0\0\0\1\0".chr($orientation)."\0\0\0\0\0\0";
}

it('keeps the parts of a JPEG that make up the picture, and drops the rest', function (): void {
    $jfif = "JFIF\0\1\2\1\0\x48\0\x48";
    $adobe = "Adobe\0\x64\0\0\0\0\1";

    $given = "\xFF\xD8"
        // A header with a preview in it, and the preview of another kind
        .cleanerBytesSegment(0xE0, "{$jfif}\1\1abc")
        .cleanerBytesSegment(0xE0, "JFXX\0\x13preview")
        // Marks that stand alone
        ."\xFF\x01\xFF\xD0\xFF\xD7"
        // Parts that hold what looks like another part
        .cleanerBytesSegment(0x02, cleanerBytesSegment(0xDB, 'fake'))
        .cleanerBytesSegment(0xD8, cleanerBytesSegment(0xDB, 'fake'))
        .cleanerBytesSegment(0xFE, "JFIF\0 in a comment")
        .cleanerBytesSegment(0xFE, 'Adobe in a comment')
        .cleanerBytesSegment(0xFE, '')
        .cleanerBytesSegment(0xEE, "{$adobe}private")
        .cleanerBytesSegment(0xEE, $adobe)
        .cleanerBytesSegment(0xEE, substr($adobe, 0, 11))
        .cleanerBytesSegment(0xEE, 'Another program')
        .cleanerBytesSegment(0xE1, "Exif\0\0private")
        .cleanerBytesSegment(0xE2, "ICC_PROFILE\0\1\1profile")
        .cleanerBytesSegment(0xE2, "MPF\0 more pictures")
        // The ends of the range that describes the picture
        .cleanerBytesSegment(0xBF, 'no')
        .cleanerBytesSegment(0xC0, 'yes')
        .cleanerBytesSegment(0xCF, 'yes')
        .cleanerBytesSegment(0xDF, 'yes')
        .cleanerBytesSegment(0xDA, 'scan')."one\xFF\0two\xFF\xD3three"
        .cleanerBytesSegment(0xDA, 'scan').'four'
        ."\xFF\xD9private";

    $result = fn (string $details): string => "\xFF\xD8"
        .cleanerBytesSegment(0xE0, "{$jfif}\0\0")
        .$details
        .cleanerBytesSegment(0xEE, $adobe)
        .cleanerBytesSegment(0xEE, $adobe)
        .cleanerBytesSegment(0xE2, "ICC_PROFILE\0\1\1profile")
        .cleanerBytesSegment(0xC0, 'yes')
        .cleanerBytesSegment(0xCF, 'yes')
        .cleanerBytesSegment(0xDF, 'yes')
        .cleanerBytesSegment(0xDA, 'scan')."one\xFF\0two\xFF\xD3three"
        .cleanerBytesSegment(0xDA, 'scan').'four'
        ."\xFF\xD9";

    expect(cleanerBytesResult($this->directory, $given))->toBe(bin2hex($result('')))
        ->and(cleanerBytesResult($this->directory, $given, 'kept', 6))->toBe(bin2hex($result(
            cleanerBytesSegment(0xE1, "Exif\0\0".cleanerBytesExif(6))
            .cleanerBytesSegment(0xE1, "http://ns.adobe.com/xap/1.0/\0kept")
        )));
});

it('keeps a JPEG whose first part is not a header', function (): void {
    $bytes = "\xFF\xD8".cleanerBytesSegment(0xDB, 'table').cleanerBytesSegment(0xDA, 'scan')."picture\xFF\xD9";

    expect(cleanerBytesResult($this->directory, $bytes))->toBe(bin2hex($bytes));
});

it('keeps a JPEG picture that breaks off', function (string $picture): void {
    $bytes = "\xFF\xD8".cleanerBytesSegment(0xDA, 'scan').$picture;

    expect(cleanerBytesResult($this->directory, $bytes))->toBe(bin2hex($bytes));
})->with(['part of the way' => 'picture', 'at its start' => '']);

it('refuses a damaged JPEG', function (string $bytes): void {
    expect(fn (): string => cleanerBytesResult($this->directory, "\xFF\xD8{$bytes}"))
        ->toThrow(RuntimeException::class, 'The JPEG is damaged.');
})->with([
    'no more parts' => [cleanerBytesSegment(0xDB, 'table')],
    'a length as its last two bytes' => [cleanerBytesSegment(0xDB, '')],
    'a length too short to be one' => ["\xFF\xDB\0\1".cleanerBytesSegment(0xDA, 'scan')."picture\xFF\xD9"],
    'a scan that breaks off inside its header' => ["\xFF\xDA\0\x06sca"],
]);

it('writes details up to the size a JPEG segment holds', function (): void {
    $picture = cleanerBytesSegment(0xDA, 'scan')."picture\xFF\xD9";
    $longest = str_repeat('a', 65502);

    expect(cleanerBytesResult($this->directory, "\xFF\xD8{$picture}", $longest))
        ->toBe(bin2hex("\xFF\xD8\xFF\xE1\xFF\xFDhttp://ns.adobe.com/xap/1.0/\0{$longest}{$picture}"))
        ->and(fn (): string => cleanerBytesResult($this->directory, "\xFF\xD8{$picture}", "{$longest}a"))
        ->toThrow(RuntimeException::class, 'The details to keep are too long for a JPEG.');
});

it('keeps the parts of a PNG that say how it looks, and drops the rest', function (): void {
    $kept = '';
    $given = '';

    foreach ([
        'PLTE', 'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'mDCV', 'cLLI', 'bKGD', 'hIST', 'pHYs',
        'acTL', 'fcTL', 'IDAT', 'fdAT',
    ] as $name) {
        $kept .= cleanerBytesChunk($name, "data of {$name}");
        $given .= cleanerBytesChunk($name, "data of {$name}");
    }

    foreach (['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME', 'sPLT', 'abCd'] as $name) {
        $given .= cleanerBytesChunk($name, 'private');
    }

    $header = "\x89PNG\r\n\x1A\n".cleanerBytesChunk('IHDR', 'thirteen bytes');
    $end = cleanerBytesChunk('IEND', '');

    expect(cleanerBytesResult($this->directory, "{$header}{$given}{$end}private"))->toBe(bin2hex("{$header}{$kept}{$end}"))
        ->and(cleanerBytesResult($this->directory, "{$header}{$given}{$end}", 'kept', 6))->toBe(bin2hex(
            $header
            .cleanerBytesChunk('eXIf', cleanerBytesExif(6))
            .cleanerBytesChunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0kept")
            .$kept.$end
        ));
});

it('closes a PNG that breaks off', function (string $rest, string $kept): void {
    $start = "\x89PNG\r\n\x1A\n".cleanerBytesChunk('IHDR', 'thirteen bytes').cleanerBytesChunk('IDAT', 'picture');

    expect(cleanerBytesResult($this->directory, $start.$rest))->toBe(bin2hex($start.$kept.cleanerBytesChunk('IEND', '')));
})->with([
    'after a part' => [cleanerBytesChunk('pHYs', 'density'), cleanerBytesChunk('pHYs', 'density')],
    'inside a length' => ["\0\0\0", ''],
    'before a name' => ["\0\0\0\4", ''],
    'after a name' => ["\0\0\0\4pHYs", ''],
    'inside a picture' => ["\0\0\0\x09IDATmore", cleanerBytesChunk('IDAT', 'more')],
    'inside the checksum of a picture' => [substr(cleanerBytesChunk('IDAT', 'more'), 0, -2), cleanerBytesChunk('IDAT', 'more')],
    'inside another part' => ["\0\0\0\x09pHYsmore", ''],
]);

it('refuses a PNG with no picture in it', function (string $rest): void {
    expect(fn (): string => cleanerBytesResult(
        $this->directory,
        "\x89PNG\r\n\x1A\n".cleanerBytesChunk('IHDR', 'thirteen bytes').$rest
    ))->toThrow(RuntimeException::class, 'The PNG is damaged.');
})->with(['that ends' => [cleanerBytesChunk('IEND', '')], 'that breaks off' => ['']]);

it('keeps the parts of a WebP that make up the picture, and drops the rest', function (): void {
    // Its flags say that a profile, transparency, EXIF and XMP follow
    $header = fn (int $flags): string => cleanerBytesPiece('VP8X', chr($flags)."\0\0\0\x0F\0\0\x07\0\0");
    $kept = [cleanerBytesPiece('ICCP', 'odd'), cleanerBytesPiece('ALPH', 'even'), cleanerBytesPiece('VP8 ', 'picture')];
    $given = cleanerBytesWebp(
        $header(0x3C),
        ...[...$kept, cleanerBytesPiece('EXIF', 'private'), cleanerBytesPiece('XMP ', 'private'), cleanerBytesPiece('NOTE', 'private')]
    );

    expect(cleanerBytesResult($this->directory, "{$given}private"))->toBe(bin2hex(cleanerBytesWebp($header(0x30), ...$kept)))
        ->and(cleanerBytesResult($this->directory, $given, 'odd', 1))
        ->toBe(bin2hex(cleanerBytesWebp($header(0x34), ...[...$kept, cleanerBytesPiece('XMP ', 'odd')])))
        ->and(cleanerBytesResult($this->directory, $given, null, 6))
        ->toBe(bin2hex(cleanerBytesWebp($header(0x38), ...[...$kept, cleanerBytesPiece('EXIF', cleanerBytesExif(6))])))
        ->and(cleanerBytesResult($this->directory, $given, 'even', 6))
        ->toBe(bin2hex(cleanerBytesWebp(
            $header(0x3C),
            ...[...$kept, cleanerBytesPiece('EXIF', cleanerBytesExif(6)), cleanerBytesPiece('XMP ', 'even')]
        )));
});

it('keeps the frames of an animated WebP without what was added to them', function (): void {
    $header = cleanerBytesPiece('VP8X', "\x02\0\0\0\x0F\0\0\x07\0\0");
    $loop = cleanerBytesPiece('ANIM', "\0\0\0\0\0\0");
    $frame = fn (string $more): string => cleanerBytesPiece('ANMF', 'sixteen of bytes'
        .cleanerBytesPiece('ALPH', 'odd').$more.cleanerBytesPiece('VP8 ', 'even').cleanerBytesPiece('VP8L', 'odd'));

    expect(cleanerBytesResult($this->directory, cleanerBytesWebp(
        $header,
        $loop,
        $frame(cleanerBytesPiece('NOTE', 'private')),
        $frame('')
    )))->toBe(bin2hex(cleanerBytesWebp($header, $loop, $frame(''), $frame(''))));
});

it('keeps the flags of a WebP that it does not know', function (): void {
    $header = fn (int $flags): string => cleanerBytesPiece('VP8X', chr($flags)."\0\0\0\x0F\0\0\x07\0\0");
    $picture = cleanerBytesPiece('VP8 ', 'picture');

    expect(cleanerBytesResult($this->directory, cleanerBytesWebp($header(0xFF), $picture)))
        ->toBe(bin2hex(cleanerBytesWebp($header(0xF3), $picture)));
});

it('reads the frame of an animated WebP up to its end', function (): void {
    $header = cleanerBytesPiece('VP8X', "\x02\0\0\0\x0F\0\0\x07\0\0");
    $picture = 'sixteen of bytes'.cleanerBytesPiece('VP8 ', 'even');

    // A last chunk that holds nothing is kept
    $empty = cleanerBytesWebp($header, cleanerBytesPiece('ANMF', $picture.cleanerBytesPiece('ALPH', '')));
    expect(cleanerBytesResult($this->directory, $empty))->toBe(bin2hex($empty));

    // Seven bytes at the end of the file are too few to be a chunk
    $extra = cleanerBytesWebp($header, cleanerBytesPiece('ANMF', "{$picture}seven b"));
    expect(cleanerBytesResult($this->directory, substr($extra, 0, -1)))
        ->toBe(bin2hex(cleanerBytesWebp($header, cleanerBytesPiece('ANMF', $picture))));
});

it('leaves a simple WebP simple when it has no details to add', function (string $name): void {
    $bytes = cleanerBytesWebp(cleanerBytesPiece($name, 'the picture data'));

    expect(cleanerBytesResult($this->directory, $bytes))->toBe(bin2hex($bytes));
})->with(['VP8 ', 'VP8L']);

it('adds the header that details need to a simple WebP', function (string $piece, string $header): void {
    expect(cleanerBytesResult($this->directory, cleanerBytesWebp($piece), 'kept'))
        ->toBe(bin2hex(cleanerBytesWebp(cleanerBytesPiece('VP8X', $header), $piece, cleanerBytesPiece('XMP ', 'kept'))))
        ->and(cleanerBytesResult($this->directory, cleanerBytesWebp($piece), null, 6))
        ->toBe(bin2hex(cleanerBytesWebp(
            cleanerBytesPiece('VP8X', chr(ord($header[0]) ^ 0x0C).substr($header, 1)),
            $piece,
            cleanerBytesPiece('EXIF', cleanerBytesExif(6))
        )));
})->with([
    // The two highest bits of each size say how to scale it, and are no part of it
    'with loss' => [
        cleanerBytesPiece('VP8 ', "\1\2\3\x9D\x01\x2A".pack('vv', 0xC000 | 16383, 0xC000 | 301).'data'),
        "\x04\0\0\0\xFE\x3F\0\x2C\x01\0",
    ],
    'with loss, the other way around' => [
        cleanerBytesPiece('VP8 ', "\1\2\3\x9D\x01\x2A".pack('vv', 301, 16383).'data'),
        "\x04\0\0\0\x2C\x01\0\xFE\x3F\0",
    ],
    'without loss' => [
        cleanerBytesPiece('VP8L', "\x2F".pack('V', 16383 | 300 << 14).'data'),
        "\x04\0\0\0\xFF\x3F\0\x2C\x01\0",
    ],
    'without loss, with transparency and a version' => [
        cleanerBytesPiece('VP8L', "\x2F".pack('V', 300 | 16383 << 14 | 1 << 28 | 7 << 29).'data'),
        "\x14\0\0\0\x2C\x01\0\xFF\x3F\0",
    ],
    'without loss or transparency, with a version' => [
        cleanerBytesPiece('VP8L', "\x2F".pack('V', 300 | 16383 << 14 | 7 << 29).'data'),
        "\x04\0\0\0\x2C\x01\0\xFF\x3F\0",
    ],
]);

it('reads a WebP whose last chunk lacks its padding, or that has a few bytes too many', function (): void {
    $piece = cleanerBytesPiece('VP8 ', 'picture');
    $clean = bin2hex(cleanerBytesWebp($piece));

    expect(cleanerBytesResult($this->directory, substr(cleanerBytesWebp($piece), 0, -1)))->toBe($clean)
        // A stated end before the padding, with something else in its place
        ->and(cleanerBytesResult($this->directory, 'RIFF'.pack('V', 19).'WEBP'.substr($piece, 0, -1).'private'))->toBe($clean)
        ->and(cleanerBytesResult($this->directory, cleanerBytesWebp($piece, 'seven b')))->toBe($clean)
        ->and(cleanerBytesResult($this->directory, cleanerBytesWebp($piece, cleanerBytesPiece('NOTE', ''))))->toBe($clean)
        ->and(cleanerBytesResult($this->directory, cleanerBytesWebp($piece, cleanerBytesPiece('ALPH', ''))))
        ->toBe(bin2hex(cleanerBytesWebp($piece, cleanerBytesPiece('ALPH', ''))));
});

it('refuses a damaged WebP', function (string $bytes): void {
    expect(fn (): string => cleanerBytesResult($this->directory, $bytes))
        ->toThrow(RuntimeException::class, 'The WebP is damaged.');
})->with([
    'a chunk that runs past the end' => [cleanerBytesWebp(cleanerBytesPiece('VP8 ', 'even'), 'VP8 '.pack('V', 9).'short')." \0"],
    'a chunk one byte past the end' => [cleanerBytesWebp('VP8 '.pack('V', 7).'pictur')],
    'a frame whose chunk runs past its end' => [cleanerBytesWebp(
        cleanerBytesPiece('VP8X', "\x02\0\0\0\x0F\0\0\x07\0\0"),
        cleanerBytesPiece('ANMF', 'sixteen of bytesVP8 '.pack('V', 6).'even'),
        cleanerBytesPiece('NOTE', 'private')
    )],
    'no chunks' => [cleanerBytesWebp()],
    'a header alone' => [cleanerBytesWebp(cleanerBytesPiece('VP8X', "\0\0\0\0\x0F\0\0\x07\0\0"))],
    'frames without a header' => [cleanerBytesWebp(cleanerBytesPiece('ANMF', 'sixteen of bytes'))],
]);

/**
 * Build the start of a GIF.
 *
 * @param  int  $flags  The byte that says whether shared colors follow, and how many.
 */
function cleanerBytesGif(int $flags = 0): string
{
    return "GIF89a\4\0\4\0".chr($flags)."\0\0";
}

it('keeps the frames, timing and repeat count of a GIF, and drops the rest', function (): void {
    $timing = "!\xF9\4\0\x0A\0\0\0";
    $repeat = "!\xFF\x0BNETSCAPE2.0\3\1\5\0\0";
    $other = "!\xFF\x0BANIMEXTS1.0\3\1\7\0\0";
    $frame = ",\0\0\0\0\4\0\4\0\0\2\3abc\2de\0";

    // A frame with 2 colors of its own, after a shared table of 8
    $colorful = ",\0\0\0\0\4\0\4\0\x80".'sixcol'."\2\1a\0";
    $start = cleanerBytesGif(0x82).str_repeat('rgb', 8);

    $given = $start.$repeat.$timing.$frame."\0\0"
        ."!\xFE\7private\0"
        ."!\xFF\x0BXMP DataXMP\7private\0"
        ."!\xFF\x0BNETSCAPE2.0\3\2\5\0\0"
        .substr($other, 0, -1)."\7private\0"
        .$timing.$colorful;

    $clean = $start.$repeat.$timing.$frame.$other.$timing.$colorful;
    $tail = "\1";

    for ($value = 255; $value >= 0; $value--) {
        $tail .= chr($value);
    }

    expect(cleanerBytesResult($this->directory, "{$given};private"))->toBe(bin2hex("{$clean};"))
        // One that ends without saying so
        ->and(cleanerBytesResult($this->directory, $given))->toBe(bin2hex("{$clean};"))
        ->and(cleanerBytesResult($this->directory, "{$given};", 'kept'))
        ->toBe(bin2hex("{$clean}!\xFF\x0BXMP DataXMPkept{$tail}\0;"));
});

it('reads the size of the colors of a GIF', function (string $bytes): void {
    expect(cleanerBytesResult($this->directory, $bytes))->toBe(bin2hex($bytes));
})->with([
    // Every setting but the one that says there are colors
    'none, with other settings' => [cleanerBytesGif(0x7F).",\0\0\0\0\4\0\4\0\x7F\2\1a\0;"],
    'four shared, and four of a frame' => [
        cleanerBytesGif(0x81).str_repeat('rgb', 4).",\0\0\0\0\4\0\4\0\x81".str_repeat('rgb', 4)."\2\1a\0;",
    ],
]);

it('closes a GIF that breaks off', function (string $rest, string $kept): void {
    $start = cleanerBytesGif().",\0\0\0\0\4\0\4\0\0\2\3abc\0";

    expect(cleanerBytesResult($this->directory, $start.$rest))->toBe(bin2hex("{$start}{$kept};"));
})->with([
    'before the end of a frame' => [",\0\0\0\0\4\0\4\0\0\2\3abc", ",\0\0\0\0\4\0\4\0\0\2\3abc\0"],
    'inside a piece of a frame' => [",\0\0\0\0\4\0\4\0\0\2\3a", ",\0\0\0\0\4\0\4\0\0\2\3a\0\0\0"],
    'inside a repeat count' => ["!\xFF\x0BNETSCAPE2.0\3\1\5", ''],
    'after a repeat count' => ["!\xFF\x0BNETSCAPE2.0\3\1\5\0", "!\xFF\x0BNETSCAPE2.0\3\1\5\0\0"],
    'after the start of a part' => ['!', ''],
]);

it('refuses a damaged GIF', function (string $bytes): void {
    expect(fn (): string => cleanerBytesResult($this->directory, $bytes))
        ->toThrow(RuntimeException::class, 'The GIF is damaged.');
})->with([
    'no picture' => [cleanerBytesGif().';'],
    'an unknown part' => [cleanerBytesGif().",\0\0\0\0\4\0\4\0\0\2\1a\0private;"],
]);

it('refuses a file that breaks off inside a number', function (string $bytes): void {
    expect(fn (): string => cleanerBytesResult($this->directory, $bytes, 'kept'))
        ->toThrow(RuntimeException::class, 'The image breaks off.');
})->with(['JPEG' => ["\xFF\xD8\xFF\xDB\0"], 'WebP' => [cleanerBytesWebp(cleanerBytesPiece('VP8 ', 'ab'))]]);

it('leaves a file that only starts like a WebP alone', function (string $bytes): void {
    (new Filesystem)->put("{$this->directory}/given", $bytes);

    expect((new ImageFileCleaner(new AvifFileCleaner))->clean("{$this->directory}/given", "{$this->directory}/result", null))->toBeFalse();
})->with(['a sound' => ["RIFF\x04\0\0\0WAVE"], 'the name alone' => ["RIFX\x04\0\0\0WEBP"]]);

it('copies a file of more than a megabyte whole', function (): void {
    $bytes = "\xFF\xD8".cleanerBytesSegment(0xDA, 'scan').str_repeat('picture ', 200000)."\xFF\xD9";
    (new Filesystem)->put("{$this->directory}/given", $bytes);
    (new ImageFileCleaner(new AvifFileCleaner))->clean("{$this->directory}/given", "{$this->directory}/result", null);

    expect((new Filesystem)->hash("{$this->directory}/result"))->toBe(md5($bytes));
});
