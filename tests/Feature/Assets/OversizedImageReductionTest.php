<?php

declare(strict_types=1);

// cspell:ignore acsp ALPHACHANNEL cprt curv IHDR LEFTBOTTOM LEFTTOP mntr RIGHTBOTTOM RIGHTTOP wtpt xmpmeta

use App\Listeners\ReduceOversizedImageOnUpload;
use App\Listeners\SetAssetMetadataFromUpload;
use App\Models\Asset as AssetMetadataModel;
use App\Providers\EventServiceProvider;
use App\Services\Assets\OversizedImageReducer;
use Facades\Statamic\Assets\ExtractInfo;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\LegacyMockInterface;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Assets\ReplacementFile;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetUploaded;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Tests\TestCase;

uses(TestCase::class);

covers(ReduceOversizedImageOnUpload::class, OversizedImageReducer::class);

/**
 * Each test goes through Statamic's real upload path and the registered listeners. All but the
 * first lower the size to cover to 512 x 384, so the images they build stay small.
 *
 * @command  php artisan test --compact tests/Feature/Assets/OversizedImageReductionTest.php
 */
beforeEach(function (): void {
    Storage::fake('images');
    Storage::fake('files');

    // Statamic queues its thumbnails from the same events, and they are no part of this
    Queue::fake();

    $this->directory = storage_path('framework/testing/image-reduction-'.uniqid());
    File::ensureDirectoryExists($this->directory);
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

/**
 * Lower the size to cover, so a test can use small images.
 */
function reductionCoversSmallSize(): void
{
    Config::set('image_reduction.width', 512);
    Config::set('image_reduction.height', 384);
}

/**
 * Write an image with enough detail that a smaller copy is a smaller file.
 *
 * @param  string  $path  Absolute path, whose extension sets the format.
 * @param  int  $width  Width of the stored pixels.
 * @param  int  $height  Height of the stored pixels.
 * @param  Closure(Imagick): void|null  $change  Changes the image before it is written.
 */
function reductionImage(string $path, int $width, int $height, ?Closure $change = null): string
{
    $image = new Imagick;
    $image->newPseudoImage($width, $height, 'plasma:red-blue');
    $image->setImageCompressionQuality(95);

    if ($change instanceof Closure) {
        $change($image);
    }

    $image->writeImage($path);

    return $path;
}

/**
 * A minimal, valid RGB color profile with the Adobe RGB primaries and gamma.
 */
function reductionWideGamutProfile(): string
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

/**
 * Upload a file through Statamic and return the stored asset.
 */
function reductionUpload(string $source, string $container = 'images', ?string $name = null): Asset
{
    $found = AssetContainer::find($container);

    // Fail loudly rather than passing with no container
    if (! $found instanceof StatamicAssetContainer) {
        throw new RuntimeException("the {$container} asset container was not found");
    }

    $name ??= basename($source);

    // Upload a copy, so the test can still compare with the source
    $copy = $source.'.upload';
    File::copy($source, $copy);

    $asset = $found->makeAsset('reduction/'.$name);

    /** @var Asset $asset */
    $asset->upload(new UploadedFile($copy, $name, null, null, true));

    return $asset;
}

/**
 * The absolute path of an asset's stored file.
 */
function reductionStoredPath(Asset $asset): string
{
    $path = $asset->path();

    // Fail loudly rather than returning the disk's own directory
    if (! is_string($path)) {
        throw new RuntimeException('the asset has no path');
    }

    return Storage::disk($asset->containerHandle())->path($path);
}

/**
 * The stored file's own width and height.
 *
 * @return list<int>
 */
function reductionStoredSize(Asset $asset): array
{
    $info = getimagesize(reductionStoredPath($asset));

    return $info === false ? [] : [$info[0], $info[1]];
}

it('stores a 10000 x 4000 image at 9600 x 3840', function (): void {
    // A gradient of this size is drawn far faster than the plasma the other tests use
    $source = $this->directory.'/wide.jpg';
    $image = new Imagick;
    $image->newPseudoImage(10000, 4000, 'gradient:red-blue');
    $image->setImageCompressionQuality(95);
    $image->writeImage($source);

    $asset = reductionUpload($source);

    expect(reductionStoredSize($asset))->toBe([9600, 3840])
        ->and($asset->path())->toBe('reduction/wide.jpg');
});

it('records the new size and dimensions, on the asset and in storage', function (): void {
    reductionCoversSmallSize();

    $asset = reductionUpload(reductionImage($this->directory.'/meta.jpg', 1000, 800));

    // A later save writes what the asset holds, as an import does when it sets the alt text
    $asset->set('alt', 'A description');
    $asset->save();
    $found = mustBe(Asset::class, AssetFacade::find('images::reduction/meta.jpg'), 'the stored asset');

    foreach ([$asset, $found] as $read) {
        expect($read->meta('width'))->toBe(512)
            ->and($read->meta('height'))->toBe(410)
            ->and($read->meta('size'))->toBe(filesize(reductionStoredPath($asset)))
            ->and($read->get('alt'))->toBe('A description')
            ->and($read->get('title'))->toBe('meta');
    }
});

it('stores an image unchanged when it is not over the limit in both dimensions', function (int $width, int $height): void {
    reductionCoversSmallSize();
    $log = mustBe(LegacyMockInterface::class, Log::spy(), 'the log spy');
    $source = reductionImage($this->directory.'/small.jpg', $width, $height);

    $asset = reductionUpload($source);

    expect(file_get_contents(reductionStoredPath($asset)))->toBe(file_get_contents($source));
    $log->shouldNotHaveReceived('warning');
})->with([
    'exactly the limit' => [512, 384],
    'at the height limit' => [2000, 384],
    'at the width limit' => [512, 2000],
    'below the height limit' => [2000, 300],
    'below the width limit' => [450, 2000],
]);

it('stores an oversized image in another container unchanged', function (): void {
    reductionCoversSmallSize();
    $source = reductionImage($this->directory.'/other.jpg', 1000, 800);

    $asset = reductionUpload($source, 'files');

    expect(file_get_contents(reductionStoredPath($asset)))->toBe(file_get_contents($source));
});

it('keeps the format', function (string $extension, int $type): void {
    reductionCoversSmallSize();

    $asset = reductionUpload(reductionImage($this->directory.'/format.'.$extension, 1000, 800));
    $info = getimagesize(reductionStoredPath($asset));

    expect($info === false ? [] : [$info[0], $info[1], $info[2]])->toBe([512, 410, $type]);
})->with([
    'jpg' => ['jpg', IMAGETYPE_JPEG],
    'jpeg' => ['jpeg', IMAGETYPE_JPEG],
    'png' => ['png', IMAGETYPE_PNG],
    'webp' => ['webp', IMAGETYPE_WEBP],
]);

it('reduces a file whose extension is in capitals', function (): void {
    reductionCoversSmallSize();
    Config::set('statamic.assets.lowercase', false);

    $asset = reductionUpload(reductionImage($this->directory.'/LOUD.JPG', 1000, 800));

    expect($asset->path())->toBe('reduction/LOUD.JPG')
        ->and(reductionStoredSize($asset))->toBe([512, 410]);
});

it('saves a JPEG at the configured quality', function (): void {
    reductionCoversSmallSize();
    Config::set('image_reduction.quality', 60);

    $asset = reductionUpload(reductionImage($this->directory.'/quality.jpg', 1000, 800));

    expect((new Imagick(reductionStoredPath($asset)))->getImageCompressionQuality())->toBe(60);
});

it('covers the size as a rotated photo is shown, and keeps its orientation', function (int $orientation): void {
    reductionCoversSmallSize();

    // These orientations show the 1000 x 800 stored pixels as 800 x 1000
    $source = reductionImage($this->directory.'/turned.jpg', 1000, 800, function (Imagick $image) use ($orientation): void {
        $image->setImageProfile('exif', "Exif\0\0II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0".chr($orientation)."\0\0\0\0\0\0\0");

        /** @var 5|6|7|8 $orientation */
        $image->setImageOrientation($orientation);
    });

    // Show that the fixture carries the orientation
    expect(exif_read_data($source)['Orientation'] ?? null)->toBe($orientation);

    $asset = reductionUpload($source);

    // Shown 512 wide and 640 tall, so stored 640 wide and 512 tall
    expect(reductionStoredSize($asset))->toBe([640, 512])
        ->and(exif_read_data(reductionStoredPath($asset))['Orientation'] ?? null)->toBe($orientation)
        ->and($asset->meta('width'))->toBe(512)
        ->and($asset->meta('height'))->toBe(640);
})->with([
    'left top' => Imagick::ORIENTATION_LEFTTOP,
    'right top' => Imagick::ORIENTATION_RIGHTTOP,
    'right bottom' => Imagick::ORIENTATION_RIGHTBOTTOM,
    'left bottom' => Imagick::ORIENTATION_LEFTBOTTOM,
]);

it('keeps transparency', function (string $extension): void {
    reductionCoversSmallSize();

    $asset = reductionUpload(reductionImage(
        $this->directory.'/clear.'.$extension,
        1000,
        800,
        function (Imagick $image): void {
            // Clear the left half
            $image->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
            $clear = new Imagick;
            $clear->newImage(500, 800, new ImagickPixel('transparent'));
            $image->compositeImage($clear, Imagick::COMPOSITE_COPY, 0, 0);
        }
    ));
    $stored = new Imagick(reductionStoredPath($asset));

    expect(reductionStoredSize($asset))->toBe([512, 410])
        ->and($stored->getImagePixelColor(50, 200)->getColorValue(Imagick::COLOR_ALPHA))->toBe(0.0)
        ->and($stored->getImagePixelColor(450, 200)->getColorValue(Imagick::COLOR_ALPHA))->toBe(1.0);
})->with(['png', 'webp']);

it('keeps the color profile and the embedded metadata', function (string $extension): void {
    reductionCoversSmallSize();
    $profile = reductionWideGamutProfile();
    $xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"/></x:xmpmeta>';

    $asset = reductionUpload(reductionImage(
        $this->directory.'/profile.'.$extension,
        1000,
        800,
        function (Imagick $image) use ($profile, $xmp): void {
            $image->setImageProfile('icc', $profile);
            $image->setImageProfile('xmp', $xmp);
        }
    ));
    $stored = new Imagick(reductionStoredPath($asset));

    expect(reductionStoredSize($asset))->toBe([512, 410])
        ->and($stored->getImageProfile('icc'))->toBe($profile)
        ->and($stored->getImageProfile('xmp'))->toContain('adobe:ns:meta/');
})->with(['jpg', 'png', 'webp']);

it('is registered after the step that reads the metadata, for an upload and a replacement', function (): void {
    $listens = (new EventServiceProvider($this->app))->listens();
    $expected = [SetAssetMetadataFromUpload::class, ReduceOversizedImageOnUpload::class];

    expect($listens[AssetUploaded::class])->toBe($expected)
        ->and($listens[AssetReuploaded::class])->toBe($expected);
});

it('keeps the fields read from the embedded metadata, which is read at full size', function (): void {
    reductionCoversSmallSize();
    $widths = [];

    // Note the stored width at each read of the file's metadata
    ExtractInfo::shouldReceive('fromAsset')->andReturnUsing(function (Asset $asset) use (&$widths): array {
        $widths[] = reductionStoredSize($asset)[0];

        return ['xmp' => ['dc' => ['description' => ['Embedded caption']]]];
    });

    $asset = reductionUpload(reductionImage($this->directory.'/fields.jpg', 1000, 800));
    $found = mustBe(Asset::class, AssetFacade::find('images::reduction/fields.jpg'), 'the stored asset');

    expect(reductionStoredSize($asset))->toBe([512, 410])
        ->and(array_values(array_unique($widths)))->toBe([1000])
        ->and($asset->get('caption'))->toBe('Embedded caption')
        ->and($found->get('caption'))->toBe('Embedded caption');
});

it('leaves an animation unchanged', function (string $extension): void {
    reductionCoversSmallSize();
    $log = mustBe(LegacyMockInterface::class, Log::spy(), 'the log spy');
    $source = $this->directory.'/moving.'.$extension;

    if ($extension === 'png') {
        // Put an animation control chunk straight after the header chunk
        reductionImage($source, 1000, 800);
        $bytes = (string) file_get_contents($source);
        $data = 'acTL'.pack('NN', 1, 0);
        file_put_contents($source, substr($bytes, 0, 33).pack('N', 8).$data.pack('N', crc32($data)).substr($bytes, 33));
    } else {
        $frames = new Imagick;

        foreach (['red', 'blue'] as $color) {
            $frames->newImage(1000, 800, new ImagickPixel($color));
            $frames->setImageFormat($extension);
            $frames->setImageDelay(20);
        }

        $frames->writeImages($source, true);
    }

    $asset = reductionUpload($source);

    expect(file_get_contents(reductionStoredPath($asset)))->toBe(file_get_contents($source));
    $log->shouldNotHaveReceived('warning');
})->with(['gif', 'png', 'webp']);

it('leaves another format unchanged, whatever the file is named', function (): void {
    reductionCoversSmallSize();
    $log = mustBe(LegacyMockInterface::class, Log::spy(), 'the log spy');
    $source = reductionImage($this->directory.'/really.gif', 1000, 800);

    $asset = reductionUpload($source, name: 'named.jpg');

    expect(file_get_contents(reductionStoredPath($asset)))->toBe(file_get_contents($source));
    $log->shouldNotHaveReceived('warning');
});

it('rounds the other dimension to the nearest pixel', function (int $width, int $height, int $newWidth, int $newHeight): void {
    reductionCoversSmallSize();

    $asset = reductionUpload(reductionImage($this->directory.'/round.jpg', $width, $height));

    expect(reductionStoredSize($asset))->toBe([$newWidth, $newHeight]);
})->with([
    'width 640.64' => [1001, 600, 641, 384],
    'width 641.28' => [1002, 600, 641, 384],
    'height 409.6' => [1000, 800, 512, 410],
    'height 410.1' => [1000, 801, 512, 410],
]);

it('keeps the original when the reduced copy is not smaller', function (): void {
    reductionCoversSmallSize();

    // An image saved at the lowest quality is smaller than any copy at the configured one
    $source = $this->directory.'/flat.jpg';
    $image = new Imagick;
    $image->newPseudoImage(520, 390, 'plasma:red-blue');
    $image->setImageCompressionQuality(1);
    $image->writeImage($source);

    $asset = reductionUpload($source);

    expect(file_get_contents(reductionStoredPath($asset)))->toBe(file_get_contents($source))
        ->and($asset->meta('width'))->toBe(520);
});

it('keeps the original when the reduced copy is the same size', function (): void {
    reductionCoversSmallSize();
    $source = $this->directory.'/equal.jpg';
    $target = $this->directory.'/copy.jpg';
    $image = new Imagick;
    $image->newPseudoImage(520, 390, 'plasma:red-blue');
    $image->setImageCompressionQuality(1);
    $image->writeImage($source);

    // Pad the source after its image data, which decoders skip, to the size of its reduced copy
    app(OversizedImageReducer::class)->reduce($source, $target, 512, 384, Config::integer('image_reduction.quality'));
    $size = (int) filesize($target);
    file_put_contents($source, str_pad((string) file_get_contents($source), $size, "\0"));
    clearstatcache();
    expect(filesize($source))->toBe($size);

    $asset = reductionUpload($source);

    expect(file_get_contents(reductionStoredPath($asset)))->toBe(file_get_contents($source));
});

it('stores a file it cannot decode as uploaded, with a warning that names it', function (string $name, string $contents): void {
    reductionCoversSmallSize();
    $log = mustBe(LegacyMockInterface::class, Log::spy(), 'the log spy');
    $source = $this->directory.'/'.$name;
    file_put_contents($source, $contents);

    $asset = reductionUpload($source);

    expect(file_get_contents(reductionStoredPath($asset)))->toBe($contents);

    $log->shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context = []): bool => str_contains($message, 'could not be reduced')
            && $context['asset'] === 'images::reduction/'.$name
            && $context['error'] !== ''
    )->once();
})->with([
    'a file that is not an image' => ['broken.jpg', 'not an image'],
    'a PNG that ends after its header' => [
        'cut.png',
        "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNC5', 1000, 800, 8, 2, 0, 0, 0)
            .pack('N', crc32('IHDR'.pack('NNC5', 1000, 800, 8, 2, 0, 0, 0))),
    ],
]);

it('puts the original back when recording the reduced copy fails', function (): void {
    reductionCoversSmallSize();
    $log = mustBe(LegacyMockInterface::class, Log::spy(), 'the log spy');
    $source = reductionImage($this->directory.'/kept.jpg', 1000, 800);
    $failures = 0;

    // Fail the save that follows the overwrite, when the stored file is already the reduced one
    AssetMetadataModel::saving(function () use (&$failures): void {
        if ((getimagesize(Storage::disk('images')->path('reduction/kept.jpg'))[0] ?? null) === 512) {
            $failures++;

            throw new RuntimeException('The database is locked.');
        }
    });

    $asset = reductionUpload($source);

    expect($failures)->toBe(1)
        ->and(file_get_contents(reductionStoredPath($asset)))->toBe(file_get_contents($source))
        ->and($asset->meta('width'))->toBe(1000)
        ->and($asset->meta('size'))->toBe(filesize($source));

    $log->shouldHaveReceived('warning')->once();
});

it('keeps the original and removes its working copies when a step on the disk fails', function (string $step, string $error): void {
    reductionCoversSmallSize();
    $log = mustBe(LegacyMockInterface::class, Log::spy(), 'the log spy');
    $source = reductionImage($this->directory.'/safe.jpg', 1000, 800);
    $removed = [];
    $streams = [];
    $writes = 0;

    // Note each set of working copies as it is removed
    File::partialMock()->shouldReceive('deleteDirectory')->andReturnUsing(
        function (string $directory, bool $preserve = false) use (&$removed): bool {
            if (dirname($directory) === dirname(sys_get_temp_dir().'/copies')) {
                $removed[] = $directory;
            }

            return (new Filesystem)->deleteDirectory($directory, $preserve);
        }
    );

    // Break one step on the disk the upload is stored on, and leave the rest working
    $disk = mustBe(FilesystemAdapter::class, Storage::disk('images'), 'the images disk');
    $broken = Mockery::mock($disk::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();

    if (in_array($step, ['store', 'throw'], true)) {
        // The first write is the upload and the second is the reduced copy, which stops partway
        $broken->shouldReceive('put')->andReturnUsing(function (string $path, mixed $contents) use ($disk, $step, &$streams, &$writes): bool {
            /** @var resource $contents */
            $streams[] = $contents;

            if (++$writes !== 2) {
                return $disk->put($path, $contents) !== false;
            }

            $disk->put($path, 'part of a file');

            if ($step === 'throw') {
                throw new RuntimeException('The disk is full.');
            }

            return false;
        });
    } else {
        $broken->shouldReceive('readStream')->andReturnUsing(function (string $path) use ($disk, $step, &$streams): mixed {
            if ($step === 'read') {
                return null;
            }

            // Hand over all but the last bytes
            $stream = Utils::tryFopen('php://memory', 'r+b');
            fwrite($stream, substr((string) $disk->get($path), 0, -10));
            rewind($stream);
            $streams[] = $stream;

            return $stream;
        });
    }

    Storage::set('images', $broken);

    $asset = reductionUpload($source);

    // Statamic and the metadata step read the file first, and leave closing it to PHP
    $ours = $step === 'copy' ? array_slice($streams, -1) : $streams;

    expect(file_get_contents($disk->path('reduction/safe.jpg')))->toBe(file_get_contents($source))
        ->and($asset->meta('width'))->toBe(1000)
        ->and($asset->meta('size'))->toBe(filesize($source))
        ->and($removed)->toHaveCount(1)
        ->and(array_filter($removed, is_dir(...)))->toBe([])
        ->and(array_filter($ours, is_resource(...)))->toBe([]);

    // Copying the embedded details can fail on the same read, and logs a warning of its own
    $log->shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context = []): bool => $message === 'An uploaded image could not be reduced, so it was kept as uploaded.'
            && $context === ['asset' => 'images::reduction/safe.jpg', 'error' => $error]
    )->once();
})->with([
    'reading the upload' => ['read', 'The stored file could not be read.'],
    'copying the upload' => ['copy', 'The stored file could not be copied.'],
    'storing the reduced copy' => ['store', 'The file could not be stored.'],
    'storing the reduced copy, with an exception' => ['throw', 'The disk is full.'],
]);

it('reduces a replacement too', function (): void {
    reductionCoversSmallSize();
    Storage::fake('local');
    $asset = reductionUpload(reductionImage($this->directory.'/swap.jpg', 400, 300));
    $larger = reductionImage($this->directory.'/larger.jpg', 1000, 800);
    Config::set('statamic.system.file_uploads_disk', 'local');
    Storage::disk('local')->put('swap.jpg', (string) file_get_contents($larger));

    $asset->reupload(new ReplacementFile('swap.jpg'));

    expect(reductionStoredSize($asset))->toBe([512, 410])
        ->and($asset->meta('width'))->toBe(512);
});

it('removes its working copies, whether or not the image is reduced', function (bool $reduces): void {
    $directory = null;
    $permissions = null;

    // Note where the copies were, and leave one there
    $this->mock(OversizedImageReducer::class)->shouldReceive('reduce')->once()->andReturnUsing(
        function (string $source, string $target) use (&$directory, &$permissions, $reduces): bool {
            $directory = dirname($target);
            $permissions = fileperms($directory) & 0777;
            File::copy($source, $target);

            return $reduces;
        }
    );

    reductionUpload(reductionImage($this->directory.'/tidy.jpg', 600, 400));

    expect(dirname((string) $directory))->toBe(dirname(sys_get_temp_dir().'/copies'))
        ->and(basename((string) $directory))->toMatch('/^image-reduction-[0-9a-f]{16}$/')
        ->and(is_dir((string) $directory))->toBeFalse();

    // Only the owner may open the copies. Windows does not keep these permissions
    if (PHP_OS_FAMILY !== 'Windows') {
        expect($permissions)->toBe(0700);
    }
})->with([true, false]);
