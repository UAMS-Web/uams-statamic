<?php

declare(strict_types=1);

// cspell:ignore IDAT LANCZOS LEFTBOTTOM LEFTTOP Nlength RIGHTBOTTOM RIGHTTOP

namespace App\Services\Assets;

use Imagick;
use ImagickException;
use RuntimeException;

/**
 * Reduces an oversized JPEG, PNG or WebP file until it only just covers a given size.
 *
 * It uses Imagick directly, not the driver `statamic.assets.image_manipulation.driver`
 * names, because GD drops a file's color profile and embedded metadata when it saves.
 * `composer.json` requires `ext-imagick`, so it is always there.
 */
class OversizedImageReducer
{
    /**
     * The formats that are reduced, as the prefix ImageMagick reads and writes each with.
     *
     * @var array<int, string>
     */
    private const array FORMATS = [
        IMAGETYPE_JPEG => 'jpeg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
    ];

    /**
     * The EXIF orientations that show a file's stored pixels turned by a quarter.
     *
     * @var list<int>
     */
    private const array QUARTER_TURNS = [
        Imagick::ORIENTATION_LEFTTOP,
        Imagick::ORIENTATION_RIGHTTOP,
        Imagick::ORIENTATION_RIGHTBOTTOM,
        Imagick::ORIENTATION_LEFTBOTTOM,
    ];

    /**
     * Write a reduced copy of an image, when the image is larger than it needs to be.
     *
     * @param  string  $source  Absolute path of the image to read. It is not changed.
     * @param  string  $target  Absolute path to write the reduced copy to.
     * @param  int  $width  The width to cover, as the image is displayed.
     * @param  int  $height  The height to cover, as the image is displayed.
     * @param  int  $quality  The quality to save a JPEG or WebP copy at.
     * @return bool Whether a copy was written. False means the original is to be kept.
     *
     * @throws ImagickException When ImageMagick cannot decode or write the image.
     * @throws RuntimeException When the file is not an image PHP can recognize.
     */
    public function reduce(
        string $source,
        string $target,
        int $width,
        int $height,
        int $quality
    ): bool {
        // Read the format and size from the file header, whatever the file is named
        $info = @getimagesize($source);

        // Report a file that is not a readable image
        if ($info === false) {
            throw new RuntimeException('The file is not a readable image.');
        }

        [$storedWidth, $storedHeight, $type] = $info;

        // Leave every other format alone
        if (! isset(self::FORMATS[$type])) {
            return false;
        }

        // Leave an animated PNG alone, which ImageMagick reads as a single image
        if ($type === IMAGETYPE_PNG && $this->isAnimatedPng($source)) {
            return false;
        }

        // Name the format, so ImageMagick cannot pick another reader from the contents
        $format = self::FORMATS[$type];

        // Read the header alone, which is enough for the orientation and the frame count
        $header = new Imagick;
        $header->pingImage("{$format}:{$source}");

        // Leave any other animation alone, since resizing would keep one frame of it
        if ($header->getNumberImages() > 1) {
            return false;
        }

        // Turn the size to cover to match the stored pixels. Both sides are integers, so a loose
        // comparison gives the same answer
        // @pest-mutate-ignore: TrueToFalse
        if (\in_array($header->getImageOrientation(), self::QUARTER_TURNS, true)) {
            [$width, $height] = [$height, $width];
        }

        // Find the smallest scale that still covers both dimensions
        $scale = max($width / $storedWidth, $height / $storedHeight);

        // Keep an image that does not exceed both of them
        if ($scale >= 1) {
            return false;
        }

        // Resize the stored pixels; the orientation and embedded profiles stay on the image
        $image = new Imagick("{$format}:{$source}");
        $image->resizeImage(
            (int) round($storedWidth * $scale),
            (int) round($storedHeight * $scale),
            Imagick::FILTER_LANCZOS,
            // Adds no blur. ImageMagick 7 ignores this number, so no test there can tell it apart
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            1
        );

        // PNG reads this number as a compression setting, so it is only for the lossy formats
        if ($type !== IMAGETYPE_PNG) {
            $image->setImageCompressionQuality($quality);
        }

        // Write the copy in the format the original had
        $image->writeImage("{$format}:{$target}");

        // Use the copy only when it saves space
        return filesize($target) < filesize($source);
    }

    /**
     * Whether a PNG file is animated, which ImageMagick reads as a single image.
     *
     * An animated PNG declares itself with an `acTL` chunk before its first `IDAT` chunk.
     *
     * @param  string  $path  Absolute path of a PNG file.
     */
    private function isAnimatedPng(string $path): bool
    {
        $file = fopen($path, 'rb');

        // Report a file that cannot be opened. Laravel turns the warning from `fopen()` into an
        // exception first, so this only narrows the type
        // @pest-mutate-ignore: FalseToTrue
        if ($file === false) {
            throw new RuntimeException('The file could not be opened.');
        }

        // Step over the eight-byte signature to the first chunk
        fseek($file, 8);

        // Read each chunk's length and name until the image data starts. An open file reads as
        // an empty string at its end, so the cast only narrows the type
        // @pest-mutate-ignore: RemoveStringCast
        while (\strlen($chunk = (string) fread($file, 8)) === 8) {
            $name = substr($chunk, 4);

            // The chunk before the image data settles it
            if ($name === 'acTL' || $name === 'IDAT') {
                return $name === 'acTL';
            }

            /** @var array{length: int} $header */
            $header = unpack('Nlength', $chunk);

            // Step over the chunk's data and its four-byte checksum
            fseek($file, $header['length'] + 4, SEEK_CUR);
        }

        return false;
    }
}
