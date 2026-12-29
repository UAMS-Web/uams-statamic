<?php

declare(strict_types=1);

// cspell:ignore IMGTYPE acTL cICP colr colrnclx colrprof colrr ftyp gAMA iCCP nclx sRGB IDAT LANCZOS Nlength

namespace App\Services\Assets;

use Imagick;
use ImagickException;
use RuntimeException;

/**
 * Converts an image to sRGB, turns it upright and limits its size, saving it at most once.
 *
 * It uses Imagick directly, not the driver `statamic.assets.image_manipulation.driver`
 * names, because GD drops a file's color profile when it saves. `composer.json` requires
 * `ext-imagick`, so it is always there.
 */
class ImageNormalizer
{
    /**
     * The formats that can be saved again, as the prefix ImageMagick reads and writes each with.
     *
     * @var array<int, string>
     */
    private const array FORMATS = [
        IMAGETYPE_JPEG => 'jpeg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_AVIF => 'avif',
    ];

    /**
     * How far a color may move, out of 1, when its profile still counts as sRGB.
     */
    private const float SRGB_TOLERANCE = 2 / 255;

    /**
     * Write a changed copy of an image, when it needs any of the three changes.
     *
     * @param  string  $source  Absolute path of the image to read. It is not changed.
     * @param  string  $target  Absolute path to write the changed copy to.
     * @param  int  $quality  The quality to save a JPEG, WebP or AVIF copy at.
     * @param  array{int, int}|null  $cover  The width and height to just cover, as the image is
     *                                       displayed. Null leaves the size alone.
     * @param  int<1, 8>  $orientation  The EXIF orientation the file carries, from 1 to 8.
     * @return list<'reduced'|'converted'|'turned'> The changes made. None means no copy was written.
     *
     * @throws ImagickException When ImageMagick cannot decode or write the image.
     * @throws RuntimeException When the file is not an image PHP can recognize.
     */
    public function normalize(
        string $source,
        string $target,
        int $quality,
        ?array $cover = null,
        int $orientation = 1
    ): array {
        // Read the format and size from the file header, whatever the file is named
        $info = @getimagesize($source);

        // Report a file that is not a readable image
        if ($info === false) {
            throw new RuntimeException('The file is not a readable image.');
        }

        $type = $info[2];

        // Leave every other format alone
        if (! isset(self::FORMATS[$type])) {
            return [];
        }

        // Leave an animated PNG alone, which ImageMagick reads as a single image
        if ($type === IMAGETYPE_PNG && $this->isAnimatedPng($source)) {
            return [];
        }

        // Name the format, so ImageMagick cannot pick another reader from the contents
        $format = self::FORMATS[$type];
        $header = new Imagick;
        $header->pingImage("{$format}:{$source}");

        // Leave any other animation alone, since saving it would keep one frame of it
        if ($header->getNumberImages() > 1) {
            return [];
        }

        // Leave colors stated by number alone, since saving would drop the statement and shift them
        if ($this->statesColorsByNumber($source)) {
            return [];
        }

        $image = new Imagick("{$format}:{$source}");
        $changes = [];

        // Take the size afresh, since decoding an AVIF turns it as the file asks
        [$width, $height] = [$image->getImageWidth(), $image->getImageHeight()];

        // Orientation has no effect in an AVIF, which turns the picture by other means
        $turned = $type !== IMAGETYPE_AVIF && $orientation !== 1;
        $scale = $cover === null ? 1 : $this->scale($width, $height, $cover, $turned && $orientation > 4);

        // Shrink first, so the other two changes have fewer pixels to work on
        if ($scale < 1) {
            $image->resizeImage(
                (int) round($width * $scale),
                (int) round($height * $scale),
                Imagick::FILTER_LANCZOS,
                // Adds no blur. ImageMagick 7 ignores this number, so no test there can tell it apart
                // @pest-mutate-ignore: DecrementInteger, IncrementInteger
                1
            );
            $changes[] = 'reduced';
        }

        // Convert the colors
        if (! $this->isSrgb($image)) {
            $this->convertToSrgb($image);
            $changes[] = 'converted';
        }

        // Turn the picture itself, so it no longer needs the setting
        if ($turned) {
            $image->setImageOrientation($orientation);
            $image->autoOrient();
            $changes[] = 'turned';
        }

        // Keep the file as it is when it needs nothing
        if ($changes === []) {
            return [];
        }

        $this->save($image, $format, $source, $target, $quality);

        // A copy that is only reduced has to save space to be worth using
        return $changes === ['reduced'] && filesize($target) >= filesize($source) ? [] : $changes;
    }

    /**
     * Find the smallest scale that still covers a size, which is 1 or more for a small image.
     *
     * @param  int  $width  The width of the stored pixels.
     * @param  int  $height  The height of the stored pixels.
     * @param  array{int, int}  $cover  The width and height to cover, as the image is displayed.
     * @param  bool  $sideways  Whether the stored pixels are displayed turned by a quarter.
     */
    private function scale(int $width, int $height, array $cover, bool $sideways): float
    {
        // Turn the size to cover to match the stored pixels
        [$coverWidth, $coverHeight] = $sideways ? array_reverse($cover) : $cover;

        return max($coverWidth / $width, $coverHeight / $height);
    }

    /**
     * Whether an image's colors are already sRGB, or have to be taken for it.
     *
     * Profiles that mean sRGB differ in name, size and version, so this converts a set of
     * colors and looks at whether they move, rather than comparing the profile itself.
     *
     * @param  Imagick  $image  The image.
     */
    private function isSrgb(Imagick $image): bool
    {
        // Printing colors never are
        if ($image->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
            return false;
        }

        $profile = $image->getImageProfiles('icc')['icc'] ?? null;

        // Without a profile, a browser shows the colors as sRGB
        if (! \is_string($profile)) {
            return true;
        }

        // Tell the kind of color the profile is for, and leave out one that does not fit the image
        $space = substr($profile, 16, 4);

        if ($space !== 'RGB ') {
            return $space !== 'GRAY';
        }

        // Take every mix of none, half and all of the three colors
        $colors = [];

        foreach ([0.0, 0.5, 1.0] as $red) {
            foreach ([0.0, 0.5, 1.0] as $green) {
                foreach ([0.0, 0.5, 1.0] as $blue) {
                    $colors[] = $red;
                    $colors[] = $green;
                    $colors[] = $blue;
                }
            }
        }

        $count = intdiv(\count($colors), 3);
        $swatches = new Imagick;
        $swatches->newImage($count, 1, 'black');
        $swatches->setImageDepth(16);
        $swatches->importImagePixels(0, 0, $count, 1, 'RGB', Imagick::PIXEL_FLOAT, $colors);
        $swatches->setImageProfile('icc', $profile);
        $swatches->profileImage('icc', $this->profile('srgb'));

        /** @var list<float> $converted */
        $converted = $swatches->exportImagePixels(0, 0, $count, 1, 'RGB', Imagick::PIXEL_FLOAT);

        // Compare each part of each color with what it was
        foreach ($converted as $place => $value) {
            if (abs($value - $colors[$place]) > self::SRGB_TOLERANCE) {
                return false;
            }
        }

        return true;
    }

    /**
     * Convert an image's colors to sRGB, starting from the profile it carries.
     *
     * @param  Imagick  $image  The image, which is changed.
     */
    private function convertToSrgb(Imagick $image): void
    {
        $isPress = $image->getImageColorspace() === Imagick::COLORSPACE_CMYK;
        $profile = $image->getImageProfiles('icc')['icc'] ?? null;

        // Take printing colors with no usable profile to be the standard press's
        if ($isPress && (! \is_string($profile) || substr($profile, 16, 4) !== 'CMYK')) {
            $image->setImageProfile('icc', $this->profile('press'));
        }

        $image->profileImage('icc', $this->profile('srgb'));

        // A JPEG in shades of gray cannot carry a profile for color, and is taken for sRGB without it
        if ($image->getImageType() === Imagick::IMGTYPE_GRAYSCALE) {
            $image->removeImageProfile('icc');
        }
    }

    /**
     * Read one of the color profiles kept with the app, so every server converts alike.
     *
     * @param  'press'|'srgb'  $name  Which one.
     */
    private function profile(string $name): string
    {
        $profile = file_get_contents(resource_path("color-profiles/{$name}.icc"));

        // Report a missing file rather than leaving the colors wrong
        if ($profile === false) {
            throw new RuntimeException('A color profile could not be read.');
        }

        return $profile;
    }

    /**
     * Write the changed image in the format the original had.
     *
     * @param  Imagick  $image  The image.
     * @param  string  $format  The format, as ImageMagick names it.
     * @param  string  $source  Absolute path of the original.
     * @param  string  $target  Absolute path to write to.
     * @param  int  $quality  The quality to save at.
     */
    private function save(Imagick $image, string $format, string $source, string $target, int $quality): void
    {
        // PNG reads this number as a compression setting, so it is only for the lossy formats
        if ($format !== 'png') {
            $image->setImageCompressionQuality($quality);
        }

        // Keep a WebP that was saved without loss that way
        if ($format === 'webp' && str_contains((string) file_get_contents($source, length: 65536), 'VP8L')) {
            $image->setOption('webp:lossless', 'true');
        }

        $image->writeImage("{$format}:{$target}");
    }

    /**
     * Whether a PNG file is animated, which ImageMagick reads as a single image.
     *
     * An animated PNG declares itself with an `acTL` chunk before its first `IDAT` chunk.
     *
     * @param  string  $path  Absolute path of a PNG file.
     */
    public function isAnimatedPng(string $path): bool
    {
        return isset($this->pngChunks($path)['acTL']);
    }

    /**
     * Whether an image says what its colors mean with numbers, not a profile, and they are not sRGB.
     *
     * @param  string  $path  Absolute path of an image.
     */
    private function statesColorsByNumber(string $path): bool
    {
        $start = (string) file_get_contents($path, length: 65536);

        // An AVIF names its colors in a `colr` box, unless it holds a profile there
        if (substr($start, 4, 4) === 'ftyp') {
            return ! str_contains($start, 'colrprof')
                && ! str_contains($start, 'colrrICC')
                && preg_match('/colrnclx(..)(..)/s', $start, $colors) === 1
                // 1 is the range of sRGB, 13 its brightness curve, and 2 means neither is stated
                && (! \in_array($colors[1], ["\0\1", "\0\2"], true) || ! \in_array($colors[2], ["\0\1", "\0\2", "\0\6", "\0\x0D"], true));
        }

        if (! str_starts_with($start, "\x89PNG")) {
            return false;
        }

        $chunks = $this->pngChunks($path);

        // This chunk outranks the others
        if (isset($chunks['cICP'])) {
            return ! str_starts_with($chunks['cICP'], "\1\x0D");
        }

        // A profile outranks a brightness curve, which for sRGB is 45455
        return ! isset($chunks['iCCP'])
            && ! isset($chunks['sRGB'])
            && isset($chunks['gAMA'])
            && abs((int) hexdec(bin2hex($chunks['gAMA'])) - 45455) > 1000;
    }

    /**
     * Read the chunks of a PNG that come before the picture.
     *
     * @param  string  $path  Absolute path of a PNG file.
     * @return array<string, string> The first 16 bytes of each chunk, by its name.
     */
    private function pngChunks(string $path): array
    {
        $file = fopen($path, 'rb');

        // Report a file that cannot be opened. Laravel turns the warning from `fopen()` into an
        // exception first, so this only narrows the type
        // @pest-mutate-ignore: FalseToTrue
        if ($file === false) {
            throw new RuntimeException('The file could not be opened.');
        }

        $chunks = [];

        // Step over the eight-byte signature to the first chunk
        fseek($file, 8);

        // Read each chunk's length and name until the image data starts. An open file reads as
        // an empty string at its end, so the cast only narrows the type
        // @pest-mutate-ignore: RemoveStringCast
        while (\strlen($chunk = (string) fread($file, 8)) === 8) {
            $name = substr($chunk, 4);

            if ($name === 'IDAT') {
                break;
            }

            /** @var array{length: int} $header */
            $header = unpack('Nlength', $chunk);

            // Read the start of the data, then step over the rest and the four-byte checksum
            $wanted = min(16, $header['length']);
            $chunks[$name] = $wanted < 1 ? '' : (string) fread($file, $wanted);
            fseek($file, $header['length'] - $wanted + 4, SEEK_CUR);
        }

        return $chunks;
    }
}
