<?php

declare(strict_types=1);

// cspell:ignore IMGTYPE LEFTBOTTOM TRUECOLOR acsp cprt curv gifsicle jpegoptim mntr optipng pngquant wtpt xmpmeta

use App\Listeners\ProcessImageOnUpload;
use App\Services\Assets\EmbeddedMetadataBlocks;
use App\Services\Assets\ImageNormalizer;
use App\Services\Assets\ImageOptimizer;
use App\Services\Assets\StoredImageProcessor;
use App\Statamic\Eloquent\Assets\Asset;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\AssetContainer;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

uses(TestCase::class);

covers(ProcessImageOnUpload::class, ImageNormalizer::class, ImageOptimizer::class, StoredImageProcessor::class);

/**
 * Most tests go through Statamic's real upload path. The images are built here, so no real
 * photo is in the repository.
 *
 * The tests that run the programs skip on a machine that lacks them, but fail when
 * `IMAGE_PROGRAMS_REQUIRED` is set, as it is on Linux in CI.
 *
 * @command  php artisan test --compact tests/Feature/Assets/ImageProcessingTest.php
 */
beforeEach(function (): void {
    Storage::fake('images');
    Storage::fake('files');

    // Statamic queues its thumbnails from the same events, and they are no part of this
    Queue::fake();

    $this->directory = storage_path('framework/testing/image-processing-'.uniqid());
    File::ensureDirectoryExists($this->directory);
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

/**
 * Skip a test that needs a program this machine lacks, except where it has to be there.
 */
function processingNeeds(string ...$programs): void
{
    foreach ($programs as $program) {
        if ((new ExecutableFinder)->find($program) === null && ! getenv('IMAGE_PROGRAMS_REQUIRED')) {
            test()->markTestSkipped("{$program} is not installed.");
        }
    }
}

/**
 * Point the app at a directory with none of the programs.
 */
function processingWithoutPrograms(): void
{
    Config::set('image_optimization.program_directory', base_path('no-such-directory'));
}

/**
 * Write a photo-like image.
 *
 * @param  string  $path  Absolute path, whose extension sets the format.
 * @param  Closure(Imagick): void|null  $change  Changes the image before it is written.
 */
function processingImage(string $path, ?Closure $change = null, int $quality = 95): string
{
    $image = new Imagick;
    $image->newPseudoImage(240, 160, 'plasma:red-blue');

    // PNG reads this number as a compression setting
    if (! str_ends_with($path, 'png')) {
        $image->setImageCompressionQuality($quality);
    }

    if ($change instanceof Closure) {
        $change($image);
    }

    $image->writeImage($path);

    return $path;
}

/**
 * Upload a file through Statamic and return the asset.
 */
function processingUpload(string $source, string $container = 'images'): Asset
{
    // Upload a copy, so the test can still compare with the source
    $copy = $source.'.upload';
    File::copy($source, $copy);

    $found = mustBe(StatamicAssetContainer::class, AssetContainer::find($container), "the {$container} container");
    $asset = mustBe(Asset::class, $found->makeAsset('processing/'.basename($source)), 'the new asset');
    $asset->upload(new UploadedFile($copy, basename($source), null, null, true));

    return $asset;
}

/**
 * The absolute path of an asset's stored file.
 */
function processingPath(Asset $asset): string
{
    return Storage::disk(mustBeString($asset->containerHandle(), 'the container'))->path(mustBeString($asset->path(), 'the path'));
}

/**
 * The signature of an image's decoded pixels.
 */
function processingPixels(string $path): string
{
    $image = new Imagick($path);
    $image->stripImage();

    return $image->getImageSignature();
}

/**
 * The color in the middle of an image, as red, green and blue from 0 to 255.
 *
 * @return list<int>
 */
function processingColor(string $path): array
{
    $image = new Imagick($path);
    $color = $image->getImagePixelColor(intdiv($image->getImageWidth(), 2), intdiv($image->getImageHeight(), 2))->getColor();

    return [$color['r'], $color['g'], $color['b']];
}

/**
 * A minimal, valid RGB color profile with the Adobe RGB primaries and gamma.
 */
function processingWideGamutProfile(): string
{
    // Encode three numbers the way an XYZ tag holds them
    $xyz = fn (float ...$values): string => "XYZ \0\0\0\0"
        .implode('', array_map(fn (float $value): string => pack('N', (int) round($value * 65536)), $values));
    $curve = "curv\0\0\0\0".pack('Nn', 1, 0x0233)."\0\0";
    $tags = [
        'desc' => "desc\0\0\0\0".pack('N', 5)."Wide\0".str_repeat("\0", 78)."\0",
        'cprt' => "text\0\0\0\0None".str_repeat("\0", 4),
        'wtpt' => $xyz(0.9505, 1.0, 1.0891),
        'rXYZ' => $xyz(0.6097, 0.3111, 0.0195),
        'gXYZ' => $xyz(0.2053, 0.6257, 0.0609),
        'bXYZ' => $xyz(0.1492, 0.0632, 0.7446),
        'rTRC' => $curve,
        'gTRC' => $curve,
        'bTRC' => $curve,
    ];

    // List each tag with its position, after the 128-byte header and the list itself
    $list = pack('N', count($tags));
    $body = '';
    $start = 128 + 4 + 12 * count($tags);

    foreach ($tags as $name => $data) {
        $data .= str_repeat("\0", (4 - strlen($data) % 4) % 4);
        $list .= $name.pack('NN', $start + strlen($body), strlen($data));
        $body .= $data;
    }

    $header = "\0\0\0\0".pack('N', 0x02100000).'mntrRGB XYZ '.pack('n6', 2026, 1, 1, 0, 0, 0)
        .'acsp'.str_repeat("\0", 28).pack('N3', 0xF6D6, 0x10000, 0xD32D).str_repeat("\0", 48);

    return pack('N', $start + strlen($body)).$header.$list.$body;
}

it('stores a wide color profile as sRGB, so the picture looks the same', function (string $format): void {
    // This red means a stronger one in the wide profile than in sRGB
    $source = processingImage("{$this->directory}/wide.{$format}", function (Imagick $image): void {
        $image->newImage(240, 160, 'rgb(150,60,60)');
        $image->setImageProfile('icc', processingWideGamutProfile());
    });

    // Work out the color a browser that honors the profile shows
    $shown = new Imagick($source);
    $shown->profileImage('icc', (string) file_get_contents(resource_path('color-profiles/srgb.icc')));
    $expected = $shown->getImagePixelColor(120, 80)->getColor();

    $path = processingPath(processingUpload($source));
    $stored = processingColor($path);

    expect($expected['r'])->toBeGreaterThan(155)
        ->and(abs($stored[0] - $expected['r']))->toBeLessThanOrEqual(3)
        ->and(abs($stored[1] - $expected['g']))->toBeLessThanOrEqual(3)
        ->and((new Imagick($path))->getImageProfiles('icc')['icc'] ?? '')->not->toBe(processingWideGamutProfile());
})->with(['jpg', 'png', 'webp', 'avif']);

it('stores a CMYK image as sRGB, with or without a profile', function (bool $hasProfile): void {
    $source = processingImage("{$this->directory}/press.jpg", function (Imagick $image) use ($hasProfile): void {
        $image->newImage(240, 160, 'rgb(200,40,40)');
        $image->transformImageColorspace(Imagick::COLORSPACE_CMYK);

        if ($hasProfile) {
            $image->setImageProfile('icc', (string) file_get_contents(resource_path('color-profiles/press.icc')));
        }
    });

    // Work out the color the press profile gives
    $shown = new Imagick($source);
    $shown->setImageProfile('icc', (string) file_get_contents(resource_path('color-profiles/press.icc')));
    $shown->profileImage('icc', (string) file_get_contents(resource_path('color-profiles/srgb.icc')));
    $expected = $shown->getImagePixelColor(120, 80)->getColor();

    expect((new Imagick($source))->getImageColorspace())->toBe(Imagick::COLORSPACE_CMYK);

    $path = processingPath(processingUpload($source));
    [$red, $green] = processingColor($path);

    expect((new Imagick($path))->getImageColorspace())->toBe(Imagick::COLORSPACE_SRGB)
        ->and(getimagesize($path)['channels'] ?? null)->toBe(3)
        ->and($expected['r'])->toBeGreaterThan($expected['g'] + 80)
        ->and(abs($red - $expected['r']))->toBeLessThanOrEqual(3)
        ->and(abs($green - $expected['g']))->toBeLessThanOrEqual(3);
})->with(['its own profile' => true, 'no profile' => false]);

it('gives the resized copies the converted colors too', function (string $format): void {
    $source = processingImage("{$this->directory}/copies.jpg", function (Imagick $image): void {
        $image->newImage(240, 160, 'rgb(150,60,60)');
        $image->setImageProfile('icc', processingWideGamutProfile());
    });

    $path = processingPath(processingUpload($source));

    // Resize as the image driver does, which drops the profile
    $copy = "{$this->directory}/copy.{$format}";
    $image = new Imagick($path);
    $image->thumbnailImage(120, 80);
    $image->stripImage();
    $image->writeImage($copy);

    foreach (processingColor($copy) as $part => $value) {
        expect(abs($value - processingColor($path)[$part]))->toBeLessThanOrEqual(4);
    }
})->with(['jpg', 'webp']);

it('does not convert an image that is already sRGB or has no profile', function (?string $profile): void {
    $source = processingImage("{$this->directory}/plain.jpg", function (Imagick $image) use ($profile): void {
        if ($profile !== null) {
            $image->setImageProfile('icc', (string) file_get_contents(resource_path($profile)));
        }
    }, 80);

    $path = processingPath(processingUpload($source));

    expect(processingPixels($path))->toBe(processingPixels($source))
        ->and((new Imagick($path))->getImageProfiles('icc'))->toBe((new Imagick($source))->getImageProfiles('icc'));
})->with(['sRGB' => 'color-profiles/srgb.icc', 'none' => null]);

it('turns a rotated photo upright, so it looks the same without the setting', function (): void {
    $source = processingImage("{$this->directory}/turned.jpg", function (Imagick $image): void {
        // Stored on its side: the top of the scene is on the right
        $image->newImage(240, 160, 'white');
        $draw = new ImagickDraw;
        $draw->setFillColor('red');
        $draw->rectangle(180, 0, 239, 159);
        $image->drawImage($draw);
        $image->setImageProfile('exif', "Exif\0\0II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x08\0\0\0\0\0\0\0");
        $image->setImageOrientation(Imagick::ORIENTATION_LEFTBOTTOM);
    });

    // Show that the fixture carries the orientation
    expect(exif_read_data($source)['Orientation'] ?? null)->toBe(8);

    $path = processingPath(processingUpload($source));
    $stored = new Imagick($path);

    expect(array_slice((array) getimagesize($path), 0, 2))->toBe([160, 240])
        ->and($stored->getImagePixelColor(80, 10)->getColor()['g'])->toBeLessThan(20)
        ->and($stored->getImagePixelColor(80, 200)->getColor()['g'])->toBeGreaterThan(235)
        ->and((@exif_read_data($path) ?: [])['Orientation'] ?? null)->toBeNull();
});

it('keeps only the listed details in the file', function (): void {
    $source = processingImage("{$this->directory}/details.jpg", function (Imagick $image): void {
        $image->setImageProfile('xmp', '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            .'<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"'
            .' photoshop:City="Iowa City"><dc:creator><rdf:Seq><rdf:li>Nyota Uhura</rdf:li></rdf:Seq></dc:creator>'
            .'</rdf:Description></rdf:RDF></x:xmpmeta>');
    });

    $path = processingPath(processingUpload($source));

    expect(EmbeddedMetadataBlocks::fromFile($path)->xmp)->toContain('Nyota Uhura')->not->toContain('Iowa City');
});

it('makes a JPEG above quality 85 smaller', function (): void {
    processingNeeds('jpegoptim');
    $source = processingImage("{$this->directory}/high.jpg", null, 98);

    $path = processingPath(processingUpload($source));

    expect(filesize($path))->toBeLessThan((int) filesize($source))
        // Some builds of the program use tables that read as a lower number
        ->and((new Imagick($path))->getImageCompressionQuality())->toBeLessThanOrEqual(85);
});

it('keeps the pixels of a JPEG at quality 85 or below', function (int $quality): void {
    processingNeeds('jpegoptim');
    $source = processingImage("{$this->directory}/low.jpg", null, $quality);

    $path = processingPath(processingUpload($source));

    expect(processingPixels($path))->toBe(processingPixels($source))
        ->and(filesize($path))->toBeLessThanOrEqual((int) filesize($source));
})->with([60, 85]);

it('reduces a PNG graphic to a palette, but not a photographic PNG', function (): void {
    processingNeeds('pngquant', 'optipng');

    // Flat colors fit in a palette without a visible change
    $graphic = processingImage("{$this->directory}/graphic.png", function (Imagick $image): void {
        $image->newImage(240, 160, 'white');
        $image->setImageType(Imagick::IMGTYPE_TRUECOLOR);
        $image->setOption('png:color-type', '2');
    });
    $photo = processingImage("{$this->directory}/photo.png", function (Imagick $image): void {
        $image->addNoiseImage(Imagick::NOISE_GAUSSIAN);
        $image->setImageDepth(8);
    });

    $colorType = fn (string $path): int => ord((string) file_get_contents($path, offset: 25, length: 1));
    $storedPhoto = processingPath(processingUpload($photo));

    expect($colorType(processingPath(processingUpload($graphic))))->not->toBe(2)
        ->and($colorType($storedPhoto))->toBe(2)
        ->and(processingPixels($storedPhoto))->toBe(processingPixels($photo));
});

it('makes a GIF smaller without changing it', function (): void {
    processingNeeds('gifsicle');
    $source = "{$this->directory}/moving.gif";
    $animation = new Imagick;

    // Repeat a frame, which the program stores once
    foreach (['red', 'red', 'blue'] as $color) {
        $animation->newImage(200, 120, $color);
        $animation->setImageFormat('gif');
        $animation->setImageDelay(20);
    }

    $animation->writeImages($source, true);
    $path = processingPath(processingUpload($source));

    expect(filesize($path))->toBeLessThan((int) filesize($source));
});

it('stores the image and warns when a program is missing', function (string $format, string $program): void {
    processingWithoutPrograms();
    $log = Log::spy();
    $source = processingImage("{$this->directory}/missing.{$format}", function (Imagick $image): void {
        $image->setImageProperty('comment', 'SECRET-COMMENT');
    });

    $path = processingPath(processingUpload($source));

    // The details are still removed, and the picture is as uploaded
    expect((string) file_get_contents($source))->toContain('SECRET')
        ->and((string) file_get_contents($path))->not->toContain('SECRET')
        ->and(processingPixels($path))->toBe(processingPixels($source));

    $log->shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'program is missing or failed')
            && $context['program'] === $program
            && $context['asset'] === "images::processing/missing.{$format}"
    )->once();
})->with([
    ['jpg', 'jpegoptim'],
    ['png', 'pngquant'],
    ['png', 'optipng'],
    ['gif', 'gifsicle'],
]);

it('processes the portrait containers, and no other', function (string $container, bool $processed): void {
    processingWithoutPrograms();
    Storage::fake($container);
    $source = processingImage("{$this->directory}/person.jpg", function (Imagick $image): void {
        $image->setImageProperty('comment', 'SECRET-COMMENT');
    });

    $path = processingPath(processingUpload($source, $container));

    expect(str_contains((string) file_get_contents($path), 'SECRET'))->toBe(! $processed);
})->with([
    ['portraits', true],
    ['portraits_wide', true],
    ['files', false],
]);

it('changes nothing when an image is processed again', function (string $format): void {
    $asset = processingUpload(processingImage("{$this->directory}/again.{$format}"));
    $stored = file_get_contents(processingPath($asset));

    $outcome = app(StoredImageProcessor::class)->process($asset);

    expect($outcome['changes'])->toBe([])
        ->and($outcome['error'])->toBeNull()
        ->and(file_get_contents(processingPath($asset)))->toBe($stored);
})->with(['jpg', 'png', 'webp', 'avif', 'gif']);

it('reports what it would change without storing it', function (): void {
    processingWithoutPrograms();
    Config::set('image_optimization.containers', []);
    $source = processingImage("{$this->directory}/preview.jpg", function (Imagick $image): void {
        $image->setImageProperty('comment', 'SECRET-COMMENT');
    });
    $asset = processingUpload($source);

    $outcome = app(StoredImageProcessor::class)->process($asset, false);

    expect($outcome['changes'])->toBe(['cleaned'])
        ->and($outcome['before'])->toBe(filesize($source))
        ->and($outcome['after'])->toBeLessThan($outcome['before'])
        ->and(file_get_contents(processingPath($asset)))->toBe(file_get_contents($source));
});
