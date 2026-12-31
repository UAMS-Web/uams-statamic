<?php

declare(strict_types=1);

// cspell:ignore IMGTYPE acTL cICP colr colrnclx colrprof colrr ftyp gAMA iCCP nclx sRGB IDAT LANCZOS Nlength

namespace App\Services\Assets;

use Illuminate\Support\Facades\File;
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
     * How far a color may move, out of 1, when its profile still counts as sRGB: 2 steps of 255.
     */
    private const float SRGB_TOLERANCE = 0.00784313725490196;

    /**
     * How much of a file to look through for a statement near its start.
     */
    // A byte more or less finds the same statements
    // owner: @joshdaugherty, review: 2027-01-28
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    private const int START = 65536;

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
        if ($this->statesColorsByNumber($source, $type)) {
            return [];
        }

        $image = new Imagick("{$format}:{$source}");
        $changes = [];

        // Take the size afresh, since decoding an AVIF turns it as the file asks
        [$width, $height] = [$image->getImageWidth(), $image->getImageHeight()];

        // Orientation has no effect in an AVIF, which turns the picture by other means
        $turned = $type !== IMAGETYPE_AVIF && $orientation !== 1;
        $scale = $cover === null ? null : $this->scale($width, $height, $cover, $turned && $orientation > 4);

        // Shrink first, so the other two changes have fewer pixels to work on
        if ($scale !== null && $scale < 1) {
            $image->resizeImage(
                (int) round($width * $scale),
                (int) round($height * $scale),
                Imagick::FILTER_LANCZOS,
                // Adds no blur. ImageMagick 7 ignores this number, so no test there can tell it apart
                // owner: @joshdaugherty, review: 2027-01-28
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

        // Take every mix of none, half and all of the three colors, and lay them out nine to a row
        // on an image with room to spare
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

        $swatches = new Imagick;
        $swatches->newImage(\count($colors), \count($colors), 'black');
        $swatches->importImagePixels(0, 0, 9, 3, 'RGB', Imagick::PIXEL_FLOAT, $colors);
        $swatches->setImageProfile('icc', $profile);
        $swatches->profileImage('icc', $this->profile('srgb'));

        /** @var list<float> $converted */
        $converted = $swatches->exportImagePixels(0, 0, 9, 3, 'RGB', Imagick::PIXEL_FLOAT);

        // Compare each part of each color with what it was
        foreach ($converted as $place => $value) {
            // No color moves by exactly this much, so one at the limit cannot be tested
            // owner: @joshdaugherty, review: 2027-01-28
            // @pest-mutate-ignore: GreaterToGreaterOrEqual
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
    }

    /**
     * Read one of the color profiles kept with the app, so every server converts alike.
     *
     * @param  'press'|'srgb'  $name  Which one.
     */
    private function profile(string $name): string
    {
        return File::get(resource_path("color-profiles/{$name}.icc"));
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
        if ($format === 'webp' && str_contains($this->start($source), 'VP8L')) {
            $image->setOption('webp:lossless', 'true');
        }

        $image->writeImage("{$format}:{$target}");

        // An image without a profile is done, and Imagick throws when asked to remove one from it
        if ($image->getImageProfiles('icc') === []) {
            return;
        }

        // ImageMagick stores a picture with no color as shades of gray in a JPEG or PNG. That cannot
        // carry a profile for color, so write it again without one, which means sRGB
        $stored = new Imagick;
        $stored->pingImage("{$format}:{$target}");

        if ($stored->getImageColorspace() === Imagick::COLORSPACE_GRAY) {
            $image->removeImageProfile('icc');
            $image->writeImage("{$format}:{$target}");
        }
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
     * @param  int  $type  Its format, as one of PHP's `IMAGETYPE_` constants.
     */
    private function statesColorsByNumber(string $path, int $type): bool
    {
        return match ($type) {
            IMAGETYPE_AVIF => $this->avifStatesColorsByNumber($path),
            IMAGETYPE_PNG => $this->pngStatesColorsByNumber($path),
            default => false,
        };
    }

    /**
     * Whether an AVIF states its colors by number, and they are not sRGB.
     *
     * @param  string  $path  Absolute path of an AVIF file.
     */
    private function avifStatesColorsByNumber(string $path): bool
    {
        $start = $this->start($path);

        // An AVIF names its colors in a `colr` box, unless it holds a profile there
        if (str_contains($start, 'colrprof') || str_contains($start, 'colrrICC')) {
            return false;
        }

        $statement = strstr($start, 'colrnclx');

        // The first number is the range of colors, which is 1 for sRGB. The second is the brightness
        // curve, which is 1, 6 or 13 for sRGB. In both, 2 means that it is not stated
        return $statement !== false
            && preg_match('/^colrnclx\x00[\x01\x02]\x00[\x01\x02\x06\x0D]/', $statement) !== 1;
    }

    /**
     * Whether a PNG states its colors by number, and they are not sRGB.
     *
     * @param  string  $path  Absolute path of a PNG file.
     */
    private function pngStatesColorsByNumber(string $path): bool
    {
        $chunks = $this->pngChunks($path);

        // This chunk outranks the others
        if (isset($chunks['cICP'])) {
            return ! str_starts_with($chunks['cICP'], "\1\x0D");
        }

        // A profile outranks a brightness curve, which for sRGB is 45455
        return ! isset($chunks['iCCP'])
            && ! isset($chunks['sRGB'])
            && isset($chunks['gAMA'])
            && abs(hexdec(bin2hex($chunks['gAMA'])) - 45455) > 1000;
    }

    /**
     * Read the start of a file, where an image states its colors and how it was saved.
     *
     * @param  string  $path  Absolute path of a file.
     */
    private function start(string $path): string
    {
        // Laravel turns a failure to read into an exception, so the cast only narrows the type
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: RemoveStringCast
        return (string) file_get_contents($path, length: self::START);
    }

    /**
     * Read the chunks of a PNG that come before the picture.
     *
     * @param  string  $path  Absolute path of a PNG file.
     * @return array<string, string> The first 4 bytes of each chunk, by its name. A shorter chunk is
     *                               followed by part of its checksum.
     */
    private function pngChunks(string $path): array
    {
        $file = fopen($path, 'rb');

        // Report a file that cannot be opened. Laravel turns the warning from `fopen()` into an
        // exception first, so this only narrows the type
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: FalseToTrue
        if ($file === false) {
            throw new RuntimeException('The file could not be opened.');
        }

        $chunks = [];

        // Step over the eight-byte signature to the first chunk
        fseek($file, 8);

        // Read each chunk's length and name until the image data starts
        while (\strlen($chunk = $this->read($file, 8)) === 8) {
            $name = substr($chunk, 4);

            if ($name === 'IDAT') {
                break;
            }

            /** @var array{length: int} $header */
            $header = unpack('Nlength', $chunk);

            // Read four bytes, then step over as many as the data has, which also passes the
            // four-byte checksum after it
            $chunks[$name] = $this->read($file, 4);
            fseek($file, $header['length'], SEEK_CUR);
        }

        return $chunks;
    }

    /**
     * Read the next bytes of an open file, or as many as it has left.
     *
     * @param  resource  $file  The file.
     * @param  int<1, max>  $length  How many bytes to read.
     */
    private function read($file, int $length): string
    {
        // An open file reads as an empty string at its end, so the cast only narrows the type
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: RemoveStringCast
        return (string) fread($file, $length);
    }
}
