<?php

declare(strict_types=1);

// cspell:ignore iloc irot mdat

use Tests\Support\AvifFiles;

/**
 * @command  php artisan test --compact tests/Unit/Support/AvifFilesTest.php
 */

/**
 * Encode a small picture as an AVIF.
 */
function avifFilesPicture(): string
{
    $image = new Imagick;
    $image->newPseudoImage(240, 160, 'plasma:red-blue');
    $image->setImageFormat('avif');

    return $image->getImageBlob();
}

/**
 * Where the `iloc` box says the picture is, how long it says it is, and where it says so.
 *
 * An encoder may split the position over a base and a part, so the two are added up.
 *
 * @return array{position: int, length: int, lengthAt: int}
 */
function avifFilesListed(string $bytes): array
{
    $number = fn (int $at, int $size): int => (int) hexdec(bin2hex(substr($bytes, $at, $size)));

    // The version, the size of each kind of field, then the first item's number
    $at = (int) strpos($bytes, 'iloc') + 4;
    $version = $number($at, 1);
    [$sizes, $baseSizes] = [$number($at + 4, 1), $number($at + 5, 1)];
    $at += $version < 2 ? 10 : 14;

    // From version 1 on, where the data is kept. Then a source, the base and the count of parts
    $at += ($version > 0 ? 2 : 0) + 2;
    $base = $number($at, $baseSizes >> 4);
    $at += ($baseSizes >> 4) + 2 + ($version > 0 ? $baseSizes & 15 : 0);
    $lengthAt = $at + ($sizes >> 4);

    return [
        'position' => $base + $number($at, $sizes >> 4),
        'length' => $number($lengthAt, $sizes & 15),
        'lengthAt' => $lengthAt,
    ];
}

it('leaves the picture alone when it holds the same bytes as its position', function (): void {
    $bytes = avifFilesPicture();

    // Put the position of the picture inside the picture itself, as chance can (#2704)
    $start = (int) strpos($bytes, 'mdat') + 4;
    $bytes = substr_replace($bytes, pack('N', $start), $start + 100, 4);

    // The test reads the list as the encoder wrote it
    expect(avifFilesListed($bytes)['position'])->toBe($start);

    $changed = AvifFiles::withProperty($bytes, pack('N', 9)."irot\1");
    $moved = (int) strpos($changed, 'mdat') + 4;

    expect($moved)->toBe($start + 10)
        ->and(bin2hex(substr($changed, $moved)))->toBe(bin2hex(substr($bytes, $start)))
        ->and(avifFilesListed($changed)['position'])->toBe($moved);
})->coversNothing();

it('leaves the length of the picture alone when it is the same number as its position', function (): void {
    $bytes = avifFilesPicture();

    // Give the picture a length equal to its position, as chance can (#2741)
    ['position' => $start, 'lengthAt' => $lengthAt] = avifFilesListed($bytes);
    $bytes = substr_replace($bytes, pack('N', $start), $lengthAt, 4);

    expect(avifFilesListed($bytes))->toMatchArray(['position' => $start, 'length' => $start]);

    $changed = AvifFiles::withProperty($bytes, pack('N', 9)."irot\1");

    expect(avifFilesListed($changed))->toMatchArray(['position' => $start + 10, 'length' => $start]);
})->coversNothing();
