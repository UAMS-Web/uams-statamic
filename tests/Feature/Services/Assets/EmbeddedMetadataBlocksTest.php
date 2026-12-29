<?php

declare(strict_types=1);

use App\Services\Assets\EmbeddedMetadataBlocks;
use Illuminate\Support\Facades\File;
use Tests\Support\EmbeddedMetadataFiles as Files;
use Tests\TestCase;

uses(TestCase::class);

covers(EmbeddedMetadataBlocks::class);

/**
 * Read the blocks from a file with the given contents, under a name that says nothing.
 */
function embeddedBlocks(string $contents): EmbeddedMetadataBlocks
{
    $path = storage_path('framework/testing/embedded-blocks-'.uniqid('', true));
    File::ensureDirectoryExists(dirname($path));
    File::put($path, $contents);

    try {
        return EmbeddedMetadataBlocks::fromFile($path);
    } finally {
        File::delete($path);
    }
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

it('finds nothing in a file that is not there', function () {
    expect(EmbeddedMetadataBlocks::fromFile(storage_path('framework/testing/none.jpg')))
        ->toEqual(new EmbeddedMetadataBlocks);
});
