<?php

declare(strict_types=1);

// cspell:ignore acTL eXIf exif fcTL iTXt PLASMA tEXt xmpmeta

use App\Services\Assets\AvifFileCleaner;
use App\Services\Assets\EmbeddedMetadataBlocks;
use App\Services\Assets\ImageFileCleaner;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class);

covers(ImageFileCleaner::class, AvifFileCleaner::class);

/**
 * Each test builds its files with Imagick, so no real photo is in the repository.
 *
 * @command  php artisan test --compact tests/Feature/Assets/ImageFileCleanerTest.php
 */
beforeEach(function (): void {
    $this->directory = storage_path('framework/testing/image-cleaner-'.uniqid());
    File::ensureDirectoryExists($this->directory);
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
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
    $image->setImageProfile('icc', (string) file_get_contents(resource_path('color-profiles/srgb.icc')));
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

    expect(app(ImageFileCleaner::class)->clean($source, $target, cleanerKeptXmp()))->toBeTrue()
        ->and((string) file_get_contents($target))->not->toContain('SECRET')
        ->and(EmbeddedMetadataBlocks::fromFile($target)->xmp)->toContain('KEPT-VALUE')
        ->and(EmbeddedMetadataBlocks::fromFile($target)->exif)->toBeNull()
        ->and(cleanerPixels($target))->toBe(cleanerPixels($source))
        ->and(array_slice((array) getimagesize($target), 0, 3))->toBe(array_slice((array) getimagesize($source), 0, 3));
})->with(['jpg', 'png', 'webp', 'avif', 'gif']);

it('writes no details when there are none to keep', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $target = "{$this->directory}/target.{$format}";

    app(ImageFileCleaner::class)->clean($source, $target, null);

    expect(EmbeddedMetadataBlocks::fromFile($target)->xmp)->toBeNull()
        ->and((string) file_get_contents($target))->not->toContain('SECRET')
        ->and(cleanerPixels($target))->toBe(cleanerPixels($source));
})->with(['jpg', 'png', 'webp', 'avif', 'gif']);

it('gives the same bytes when it cleans its own result', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $first = "{$this->directory}/first.{$format}";
    $second = "{$this->directory}/second.{$format}";

    app(ImageFileCleaner::class)->clean($source, $first, cleanerKeptXmp());
    app(ImageFileCleaner::class)->clean($first, $second, cleanerKeptXmp());

    expect(file_get_contents($second))->toBe(file_get_contents($first));
})->with(['jpg', 'png', 'webp', 'avif', 'gif']);

it('keeps the color profile', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    $target = "{$this->directory}/target.{$format}";
    $profile = (new Imagick($source))->getImageProfiles('icc')['icc'] ?? null;

    app(ImageFileCleaner::class)->clean($source, $target, null);

    expect($profile)->toBeString()
        ->and((new Imagick($target))->getImageProfiles('icc')['icc'] ?? null)->toBe($profile);
})->with(['jpg', 'webp', 'avif']);

it('writes only the orientation of a JPEG that was not turned', function (): void {
    $source = cleanerImage("{$this->directory}/source.jpg");
    $target = "{$this->directory}/target.jpg";

    app(ImageFileCleaner::class)->clean($source, $target, null, 6);

    $exif = exif_read_data($target, 'IFD0');

    expect($exif['Orientation'] ?? null)->toBe(6)
        ->and($exif)->not->toHaveKey('Make');
});

it('drops what follows the end of a JPEG, such as a second picture', function (): void {
    $source = cleanerImage("{$this->directory}/source.jpg");
    $target = "{$this->directory}/target.jpg";
    File::append($source, 'SECRET-PICTURE');

    app(ImageFileCleaner::class)->clean($source, $target, null);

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

    app(ImageFileCleaner::class)->clean($source, $target, cleanerKeptXmp());

    expect((new Imagick($target))->getNumberImages())->toBe(3)
        ->and(cleanerPixels($target))->toBe(cleanerPixels($source))
        ->and((new Imagick($target))->getImageIterations())->toBe((new Imagick($source))->getImageIterations());
})->with(['gif', 'webp']);

it('reports a format it cannot clean, and writes nothing', function (): void {
    $source = "{$this->directory}/source.bmp";
    $image = new Imagick;
    $image->newImage(4, 4, 'red');
    $image->writeImage($source);

    expect(app(ImageFileCleaner::class)->clean($source, "{$this->directory}/target.bmp", null))->toBeFalse()
        ->and(is_file("{$this->directory}/target.bmp"))->toBeFalse();
});

it('refuses a file that is cut short', function (string $format): void {
    $source = cleanerImage("{$this->directory}/source.{$format}");
    File::put($source, substr((string) file_get_contents($source), 0, 120));

    app(ImageFileCleaner::class)->clean($source, "{$this->directory}/target.{$format}", null);
})->with(['jpg', 'png', 'webp', 'avif', 'gif'])->throws(RuntimeException::class);
