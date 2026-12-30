<?php

declare(strict_types=1);

// cspell:ignore IDAT IEND PICTURESECRET ftyp abcd hdlr iinf iloc infe ipco ipma iprp iref ispe pict pitm sPLT thmb udes ANMF mdat acTL eXIf exif fcTL iTXt PLASMA tEXt xmpmeta

use App\Services\Assets\AvifFileCleaner;
use App\Services\Assets\EmbeddedMetadataBlocks;
use App\Services\Assets\ImageFileCleaner;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\Filesystem;
use Tests\Support\TestLimits;
use Tests\Support\TestWarnings;

covers(ImageFileCleaner::class, AvifFileCleaner::class);

/**
 * Each test builds its files with Imagick, so no real photo is in the repository.
 *
 * They start no app, which would take far longer than the tests themselves. The tests of the tests
 * run them hundreds of times, and must end within the time GitHub allows.
 *
 * @command  php artisan test --compact tests/Unit/Services/Assets/ImageFileCleanerTest.php
 */
beforeEach(function (): void {
    TestLimits::apply();
    TestWarnings::refuse();
    $this->directory = sys_get_temp_dir().'/image-cleaner-'.uniqid();
    (new Filesystem)->ensureDirectoryExists($this->directory);
});

afterEach(function (): void {
    TestWarnings::restore();
    TestLimits::restore();
    (new Filesystem)->deleteDirectory($this->directory);
});

/**
 * A packet that names a place, which is one of the details to remove.
 */
function cleanerPrivateXmp(): string
{
    return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
        .'<rdf:Description rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:City="SECRET-CITY"/>'
        .'</rdf:RDF></x:xmpmeta>';
}

/**
 * The packet the tests write back.
 */
function cleanerKeptXmp(): string
{
    return str_replace(['SECRET-CITY', 'photoshop:City'], ['KEPT-VALUE', 'photoshop:Credit'], cleanerPrivateXmp());
}

/**
 * An EXIF block that holds an orientation and a camera name.
 */
function cleanerExif(int $orientation): string
{
    // Two entries: the camera, whose text follows the list, and the orientation
    return "II*\0\x08\0\0\0\x02\0"
        .pack('vvVV', 0x010F, 2, 14, 38)
        .pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
        ."\0\0\0\0SECRET-CAMERA\0";
}

/**
 * Write a small image that carries private details.
 *
 * @param  string  $path  Absolute path, whose extension sets the format.
 */
function cleanerImage(string $path): string
{
    $image = new Imagick;
    $image->newPseudoImage(96, 64, 'plasma:red-blue');
    $image->setImageProfile('xmp', cleanerPrivateXmp());
    $image->setImageProfile('exif', "Exif\0\0".cleanerExif(6));
    $image->setImageProfile('icc', (string) file_get_contents(dirname(__DIR__, 4).'/resources/color-profiles/srgb.icc'));
    $image->setImageProperty('comment', 'SECRET-COMMENT');
    $image->writeImage($path);

    return $path;
}

/**
 * A fingerprint of an image's decoded pixels.
 */
function cleanerPixels(string $path): string
{
    $image = new Imagick($path);
    $image->stripImage();
    $signatures = '';

    // Take every frame, so an animation is compared in full
    foreach ($image as $frame) {
        $signatures .= $frame->getImageSignature().$frame->getImageDelay().' ';
    }

    return $signatures;
}

it('removes every detail and writes the kept ones, without changing a pixel', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $target = "{$this->directory}/target.{$format}";

    // Make sure there is something to remove
    expect((string) file_get_contents($source))->toContain('SECRET');

    expect((new ImageFileCleaner(new AvifFileCleaner))->clean($source, $target, cleanerKeptXmp()))->toBeTrue()
        ->and((string) file_get_contents($target))->not->toContain('SECRET')
        ->and(EmbeddedMetadataBlocks::fromStream(Utils::tryFopen($target, 'rb'))->xmp)->toContain('KEPT-VALUE')
        ->and(EmbeddedMetadataBlocks::fromStream(Utils::tryFopen($target, 'rb'))->exif)->toBeNull()
        ->and(cleanerPixels($target))->toBe(cleanerPixels($source))
        ->and(array_slice((array) getimagesize($target), 0, 3))->toBe(array_slice((array) getimagesize($source), 0, 3));
})->with(['jpg', 'png', 'webp', 'avif', 'gif']);

it('writes no details when there are none to keep', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $target = "{$this->directory}/target.{$format}";

    (new ImageFileCleaner(new AvifFileCleaner))->clean($source, $target, null);

    expect(EmbeddedMetadataBlocks::fromStream(Utils::tryFopen($target, 'rb'))->xmp)->toBeNull()
        ->and((string) file_get_contents($target))->not->toContain('SECRET')
        ->and(cleanerPixels($target))->toBe(cleanerPixels($source));
})->with(['jpg', 'png', 'webp', 'avif', 'gif']);

it('gives the same bytes when it cleans its own result', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $first = "{$this->directory}/first.{$format}";
    $second = "{$this->directory}/second.{$format}";

    (new ImageFileCleaner(new AvifFileCleaner))->clean($source, $first, cleanerKeptXmp());
    (new ImageFileCleaner(new AvifFileCleaner))->clean($first, $second, cleanerKeptXmp());

    expect(file_get_contents($second))->toBe(file_get_contents($first));
})->with(['jpg', 'png', 'webp', 'avif', 'gif']);

it('keeps the color profile', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $target = "{$this->directory}/target.{$format}";
    $profile = (new Imagick($source))->getImageProfiles('icc')['icc'] ?? null;

    (new ImageFileCleaner(new AvifFileCleaner))->clean($source, $target, null);

    expect($profile)->toBeString()
        ->and((new Imagick($target))->getImageProfiles('icc')['icc'] ?? null)->toBe($profile);
})->with(['jpg', 'webp', 'avif']);

it('writes only the orientation of a JPEG that was not turned', function (): void {
    $source = cleanerImage("{$this->directory}/source.jpg");
    $target = "{$this->directory}/target.jpg";

    (new ImageFileCleaner(new AvifFileCleaner))->clean($source, $target, null, 6);

    $exif = exif_read_data($target, 'IFD0');

    expect($exif['Orientation'] ?? null)->toBe(6)
        ->and($exif)->not->toHaveKey('Make');
});

it('drops what follows the end of a JPEG, such as a second picture', function (): void {
    $source = cleanerImage("{$this->directory}/source.jpg");
    $target = "{$this->directory}/target.jpg";
    (new Filesystem)->append($source, 'SECRET-PICTURE');

    (new ImageFileCleaner(new AvifFileCleaner))->clean($source, $target, null);

    expect((string) file_get_contents($target))->not->toContain('SECRET')->toEndWith("\xFF\xD9");
});

it('keeps an animation', function (string $format): void {
    $source = "{$this->directory}/source.{$format}";
    $target = "{$this->directory}/target.{$format}";
    $animation = new Imagick;

    foreach (['red', 'green', 'blue'] as $color) {
        $animation->newImage(40, 30, $color);
        $animation->setImageFormat($format);
        $animation->setImageDelay(20);
    }

    $animation->setImageIterations(0);
    $animation->writeImages($source, true);

    (new ImageFileCleaner(new AvifFileCleaner))->clean($source, $target, cleanerKeptXmp());

    expect((new Imagick($target))->getNumberImages())->toBe(3)
        ->and(cleanerPixels($target))->toBe(cleanerPixels($source))
        ->and((new Imagick($target))->getImageIterations())->toBe((new Imagick($source))->getImageIterations());
})->with(['gif', 'webp']);

it('reports a format it cannot clean, and writes nothing', function (): void {
    $source = "{$this->directory}/source.bmp";
    $image = new Imagick;
    $image->newImage(4, 4, 'red');
    $image->writeImage($source);

    expect((new ImageFileCleaner(new AvifFileCleaner))->clean($source, "{$this->directory}/target.bmp", null))->toBeFalse()
        ->and(is_file("{$this->directory}/target.bmp"))->toBeFalse();
});

it('refuses a file with no picture in it', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    (new Filesystem)->put($source, substr((string) file_get_contents($source), 0, 30));

    (new ImageFileCleaner(new AvifFileCleaner))->clean($source, "{$this->directory}/target.{$format}", null);
})->with(['jpg', 'png', 'webp', 'avif', 'gif'])->throws(RuntimeException::class);

/**
 * Clean a file whose bytes are given, and return the result.
 */
function cleanerResult(string $directory, string $bytes, ?string $xmp = null, int $orientation = 1): string
{
    (new Filesystem)->put("{$directory}/given", $bytes);
    (new ImageFileCleaner(new AvifFileCleaner))->clean("{$directory}/given", "{$directory}/result", $xmp, $orientation);

    return (string) file_get_contents("{$directory}/result");
}

/**
 * Build a chunk of a PNG.
 */
function cleanerPngChunk(string $name, string $data): string
{
    return pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));
}

/**
 * Build a box of an AVIF.
 */
function cleanerBox(string $type, string $data): string
{
    return pack('N', strlen($data) + 8).$type.$data;
}

/**
 * Build an AVIF around some items, whose data is not a real picture.
 *
 * @param  string  $items  The `infe` boxes.
 * @param  string  $locations  The entries of the `iloc` box, version 2 with four-byte fields.
 * @param  string  $more  More boxes for the list.
 */
function cleanerAvif(string $items, int $count, string $locations, string $more = '', string $after = ''): string
{
    return cleanerBox('ftyp', "avif\0\0\0\0avif")
        .cleanerBox('meta', "\0\0\0\0"
            .cleanerBox('hdlr', str_repeat("\0", 8).'pict'.str_repeat("\0", 12)."SECRET-PROGRAM\0")
            .cleanerBox('pitm', "\0\0\0\0\0\1")
            .cleanerBox('iinf', "\1\0\0\0".pack('N', $count).$items)
            .cleanerBox('iloc', "\2\0\0\0\x44\0".pack('N', $count).$locations)
            .$more)
        .$after;
}

it('cleans a file with stray bytes that browsers step over', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $bytes = (string) file_get_contents($source);

    $given = match ($format) {
        // After the first segment, before the end mark, and after the stated end
        'jpg' => substr($bytes, 0, 20)."\1\2\3".substr($bytes, 20),
        'gif' => substr($bytes, 0, -1)."\0;",
        default => $bytes.'SECRET-AFTER',
    };

    (new Filesystem)->put("{$this->directory}/given.{$format}", $given);

    expect(cleanerResult($this->directory, $given))->not->toContain('SECRET')
        ->and(cleanerPixels("{$this->directory}/result"))->toBe(cleanerPixels($source));
})->with(['jpg', 'gif', 'webp']);

it('cleans a picture that breaks off, and closes it', function (string $format, string $end): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $bytes = (string) file_get_contents($source);
    $picture = (int) strrpos($bytes, $format === 'png' ? 'IDAT' : ',');
    $result = cleanerResult($this->directory, substr($bytes, 0, $picture + 400));

    expect($result)->not->toContain('SECRET')
        ->and(str_ends_with($result, $end))->toBeTrue()
        ->and(cleanerResult($this->directory, $result))->toBe($result);
})->with([
    'PNG' => ['png', "IEND\xAEB`\x82"],
    'GIF' => ['gif', "\0;"],
]);

it('closes a PNG that ends without saying so', function (): void {
    $bytes = (string) file_get_contents(cleanerImage("{$this->directory}/source.png"));
    $result = cleanerResult($this->directory, $bytes);

    expect(cleanerResult($this->directory, substr($bytes, 0, (int) strrpos($bytes, 'IEND') - 4)))->toBe($result);
});

it('removes private data that hides in a part it keeps', function (Closure $hide, string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $clean = cleanerResult($this->directory, (string) file_get_contents($source));

    $given = mustBeString($hide($clean), 'the changed file');

    expect($given)->toContain('SECRET')
        ->and(cleanerResult($this->directory, $given))->not->toContain('SECRET')
        ->and(cleanerPixels("{$this->directory}/result"))->toBe(cleanerPixels($source));
})->with([
    'after the Adobe marker of a JPEG' => [
        fn (string $clean): string => str_replace(
            "\xFF\xEE\0\x0EAdobe\0\x64\0\0\0\0\1",
            "\xFF\xEE\0\x14Adobe\0\x64\0\0\0\0\1SECRET",
            substr($clean, 0, 2)."\xFF\xEE\0\x0EAdobe\0\x64\0\0\0\0\1".substr($clean, 2)
        ),
        'jpg',
    ],
    'in an unknown segment of a JPEG' => [
        fn (string $clean): string => substr($clean, 0, 20)."\xFF\xF7\0\x08SECRET".substr($clean, 20),
        'jpg',
    ],
    'in the name of a PNG palette' => [
        fn (string $clean): string => substr($clean, 0, 33).cleanerPngChunk('sPLT', "SECRET\0\x08").substr($clean, 33),
        'png',
    ],
]);

it('keeps only the repeat count of a GIF and the picture of a WebP frame', function (string $format): void {
    $source = "{$this->directory}/source.{$format}";
    $animation = new Imagick;

    foreach (['red', 'green'] as $color) {
        $animation->newImage(40, 30, $color);
        $animation->setImageFormat($format);
        $animation->setImageDelay(20);
    }

    $animation->writeImages($source, true);
    $clean = cleanerResult($this->directory, (string) file_get_contents($source));

    // Add a piece to the repeat count, or a chunk to the first frame
    if ($format === 'gif') {
        $at = (int) strpos($clean, 'NETSCAPE2.0') + 15;
        $given = substr($clean, 0, $at)."\6SECRET".substr($clean, $at);
    } else {
        $at = (int) strpos($clean, 'ANMF');
        $length = (int) hexdec(bin2hex(strrev(substr($clean, $at + 4, 4))));
        $given = substr($clean, 0, $at + 4).pack('V', $length + 14)
            .substr($clean, $at + 8, $length).'NOTE'.pack('V', 6).'SECRET'.substr($clean, $at + 8 + $length);
        $given = substr_replace($given, pack('V', strlen($given) - 8), 4, 4);
    }

    expect($given)->toContain('SECRET')
        ->and(cleanerResult($this->directory, $given))->toBe($clean);
})->with(['gif', 'webp']);

it('writes the orientation of a PNG or WebP that was not turned', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $result = cleanerResult($this->directory, (string) file_get_contents($source), null, 6);

    expect(bin2hex((string) EmbeddedMetadataBlocks::fromStream(Utils::tryFopen("{$this->directory}/result", 'rb'))->exif))
        ->toBe(bin2hex("MM\0*".pack('NnnnNnnN', 8, 1, 0x0112, 3, 1, 6, 0, 0)))
        ->and($result)->not->toContain('SECRET')
        ->and(cleanerPixels("{$this->directory}/result"))->toBe(cleanerPixels($source));
})->with(['png', 'webp']);

it('removes everything unknown from an AVIF, and keeps the picture', function (): void {
    $source = cleanerImage("{$this->directory}/source.avif");
    $clean = cleanerResult($this->directory, (string) file_get_contents($source));

    // Content Credentials are a box of their own, after the picture
    expect(cleanerResult($this->directory, $clean.cleanerBox('uuid', 'SECRET-CREDENTIALS')))->toBe($clean)
        ->and($clean)->not->toContain('SECRET');
});

it('drops the names, titles and unknown boxes in the lists of an AVIF', function (): void {
    $items = cleanerBox('infe', "\2\0\0\0\0\1\0\0av01SECRET-NAME\0").cleanerBox('infe', "\2\0\0\0\0\2\0\0abcdSECRET\0");
    $properties = cleanerBox('iprp', cleanerBox('ipco', cleanerBox('udes', 'SECRET-TITLE').cleanerBox('ispe', str_repeat("\0", 12)))
        .cleanerBox('ipma', "\0\0\0\0\0\0\0\1\0\1\1\2"));

    // Point both items at the last bytes, which stand in for the picture
    $build = fn (int $at): string => cleanerAvif(
        $items,
        2,
        pack('NnnnNN', 1, 0, 0, 1, $at, 7).pack('NnnnNN', 2, 0, 0, 1, $at + 7, 11),
        $properties.cleanerBox('uuid', 'SECRET-BOX'),
        cleanerBox('mdat', 'PICTURESECRET-DATA')
    );

    $result = cleanerResult($this->directory, $build(strlen($build(0)) - 18));

    expect($result)->not->toContain('SECRET')->toContain('ispe')->toEndWith('mdatPICTURE')
        ->and(cleanerResult($this->directory, $result))->toBe($result);
});

it('keeps the main picture of an AVIF that calls itself a preview', function (): void {
    $build = fn (int $at): string => cleanerAvif(
        cleanerBox('infe', "\2\0\0\0\0\1\0\0av01\0"),
        1,
        pack('NnnnNN', 1, 0, 0, 1, $at, 7),
        cleanerBox('iref', "\0\0\0\0".cleanerBox('thmb', "\0\1\0\1\0\1")),
        cleanerBox('mdat', 'PICTURE')
    );

    expect(cleanerResult($this->directory, $build(strlen($build(0)) - 7)))->toEndWith('PICTURE');
});

it('refuses an AVIF whose parts repeat the same data, or are empty', function (int $parts, int $length): void {
    $locations = pack('Nnnn', 1, 0, 0, $parts).str_repeat(pack('NN', 0, $length), $parts);

    cleanerResult($this->directory, cleanerAvif(cleanerBox('infe', "\2\0\0\0\0\1\0\0av01\0"), 1, $locations));
})->with(['repeated' => [2000, 300], 'empty' => [1, 0]])->throws(RuntimeException::class, 'damaged');
