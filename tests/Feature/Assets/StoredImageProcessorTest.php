<?php

declare(strict_types=1);

use App\Services\Assets\EmbeddedImageDetailsCopier;
use App\Services\Assets\EmbeddedImageDetailsReader;
use App\Services\Assets\ImageFileCleaner;
use App\Services\Assets\ImageNormalizer;
use App\Services\Assets\ImageOptimizer;
use App\Services\Assets\KeptImageDetails;
use App\Services\Assets\StoredImageProcessor;
use App\Statamic\Eloquent\Assets\Asset;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Events\AssetSaving;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Tests\Support\TestLimits;
use Tests\TestCase;

uses(TestCase::class);

covers(StoredImageProcessor::class);

/**
 * The steps are stood in for here, to test how their results are put together. The tests of the
 * whole process are in `ImageProcessingTest`.
 *
 * @command  php artisan test --compact tests/Feature/Assets/StoredImageProcessorTest.php
 */
beforeEach(function (): void {
    TestLimits::apply();
    Storage::fake('images');
    Queue::fake();
});

afterEach(fn () => TestLimits::restore());

/**
 * A JPEG that holds an EXIF block and no picture.
 */
function processorJpeg(string $exif = ''): string
{
    $segment = $exif === '' ? '' : "\xFF\xE1".pack('n', strlen($exif) + 8)."Exif\0\0".$exif;

    return "\xFF\xD8".$segment."\xFF\xD9";
}

/**
 * Store a file and return its asset.
 */
function processorAsset(string $contents, string $path = 'processor/one.jpg'): Asset
{
    Storage::disk('images')->put($path, $contents);
    $container = mustBe(StatamicAssetContainer::class, AssetContainer::find('images'), 'the images container');
    $asset = mustBe(Asset::class, $container->makeAsset($path), 'the new asset');

    // Record what an unreadable picture cannot say about itself
    $asset->writeMeta(['data' => [], 'size' => strlen($contents), 'last_modified' => 0, 'width' => 10, 'height' => 10, 'mime_type' => 'image/jpeg', 'duration' => null]);

    return $asset;
}

/**
 * Stand in for every step.
 *
 * @param  list<string>  $changes  What the first step says it changed.
 * @param  string  $clean  What cleaning the changed copy gives.
 * @param  string|null  $cleanOriginal  What cleaning the original gives, or null when it cannot be cleaned.
 * @param  array<string, mixed>  $details  The details to copy to the asset.
 * @return MockInterface The first step, which can be given expectations.
 */
function processorSteps(array $changes, string $clean, ?string $cleanOriginal, array $details = []): MockInterface
{
    test()->mock(EmbeddedImageDetailsCopier::class)->shouldReceive('updatesFor')->andReturn($details);
    test()->mock(ImageOptimizer::class)->shouldReceive('optimize')->andReturn(['optipng']);
    test()->mock(ImageFileCleaner::class)->shouldReceive('clean')->andReturnUsing(
        function (string $source, string $target) use ($clean, $cleanOriginal): bool {
            $result = basename($source) === 'working' ? $clean : $cleanOriginal;

            if ($result === null) {
                throw new RuntimeException('The file is damaged.');
            }

            return file_put_contents($target, $result) !== false;
        }
    );

    $normalizer = test()->mock(ImageNormalizer::class);
    $normalizer->shouldReceive('normalize')->andReturn($changes)->byDefault();

    return $normalizer;
}

it('chooses the file to store, and says what changed in it', function (array $changes, string $clean, ?string $cleanOriginal, array $expected, string $stored): void {
    /** @var list<string> $changes */
    $original = processorJpeg('original');
    $asset = processorAsset($original);
    processorSteps($changes, $clean, $cleanOriginal);

    $outcome = app(StoredImageProcessor::class)->process($asset);

    expect($outcome)->toBe([
        'before' => strlen($original),
        'after' => strlen($stored),
        'changes' => $expected,
        'copied' => [],
        'stopped' => ['optipng'],
        'error' => null,
    ])->and(Storage::disk('images')->get('processor/one.jpg'))->toBe($stored);
})->with([
    'converted, whatever the size' => [['reduced', 'converted'], 'a longer result', 'short', ['reduced', 'converted', 'cleaned'], 'a longer result'],
    'turned, whatever the size' => [['turned'], 'a longer result', 'short', ['turned', 'cleaned'], 'a longer result'],
    'reduced and smaller' => [['reduced'], 'short', 'a longer result', ['reduced', 'optimized', 'cleaned'], 'short'],
    'smaller, with nothing to clean' => [[], 'short', processorJpeg('original'), ['optimized'], 'short'],
    'no smaller, but cleaned' => [['reduced'], 'result one', 'result two', ['cleaned'], 'result two'],
    'nothing to gain' => [[], 'a much longer result than before', processorJpeg('original'), [], processorJpeg('original')],
    'an original that cannot be cleaned' => [['reduced'], 'a mended file', null, ['reduced', 'optimized', 'cleaned'], 'a mended file'],
]);

it('copies the details to the asset, and says which', function (bool $store): void {
    $asset = processorAsset(processorJpeg());
    processorSteps([], 'same', processorJpeg(), ['credit' => 'Nyota Uhura', 'caption' => 'The bridge']);

    $outcome = app(StoredImageProcessor::class)->process($asset, $store);
    $saved = mustBe(Asset::class, AssetFacade::find('images::processor/one.jpg'), 'the stored asset');

    expect($outcome['copied'])->toBe(['credit', 'caption'])
        ->and($outcome['error'])->toBeNull()
        ->and($saved->get('credit'))->toBe($store ? 'Nyota Uhura' : null)
        ->and($saved->get('caption'))->toBe($store ? 'The bridge' : null);
})->with(['stored' => true, 'only reported' => false]);

it('does not save an asset that has nothing to copy', function (): void {
    $asset = processorAsset(processorJpeg());
    processorSteps([], 'a longer result', processorJpeg());
    $saves = 0;
    Event::listen(AssetSaving::class, function () use (&$saves): void {
        $saves++;
    });

    app(StoredImageProcessor::class)->process($asset);

    expect($saves)->toBe(0);
});

it('keeps the file, and reports why, when the details cannot be saved', function (): void {
    $original = processorJpeg('original');
    $asset = processorAsset($original);
    processorSteps(['converted'], 'result', null, ['credit' => 'Nyota Uhura']);
    Event::listen(AssetSaving::class, fn (): bool => false);
    $log = Log::spy();

    $outcome = app(StoredImageProcessor::class)->process($asset);

    expect($outcome)->toBe([
        'before' => 0,
        'after' => 0,
        'changes' => [],
        'copied' => [],
        'stopped' => [],
        'error' => 'The embedded details could not be saved on the asset.',
    ])->and(Storage::disk('images')->get('processor/one.jpg'))->toBe($original);
    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context === [
        'asset' => 'images::processor/one.jpg',
        'error' => 'The embedded details could not be saved on the asset.',
    ])->once();
});

it('gives the names and the notice to the details that stay', function (mixed $creators, mixed $notice, array $expected): void {
    $asset = processorAsset(processorJpeg());
    processorSteps([], 'same', processorJpeg());
    $this->mock(EmbeddedImageDetailsReader::class)->shouldReceive('read')
        ->andReturn(array_filter(['creators' => $creators, 'copyright_notice' => $notice]));
    $this->mock(KeptImageDetails::class)->shouldReceive('packet')->once()
        ->withArgs(fn (?string $xmp, array $names, ?string $text): bool => [$names, $text] === $expected)
        ->andReturnNull();

    expect(app(StoredImageProcessor::class)->process($asset)['error'])->toBeNull();
})->with([
    'both' => [['James T. Kirk', 1701, 'Spock'], '2026 Starfleet', [['James T. Kirk', 'Spock'], '2026 Starfleet']],
    'neither' => [null, null, [[], null]],
    'a notice that is not text' => [null, ['2026'], [[], null]],
]);

/**
 * An EXIF block whose list of values is after `$before` and holds the given entries.
 *
 * @param  list<string>  $entries  The entries, of 12 bytes each.
 * @param  string  $before  Bytes between the header and the list.
 * @param  string  $after  Bytes after the list.
 */
function processorExif(array $entries, bool $little, string $before = '', string $after = ''): string
{
    return ($little ? "II*\0" : "MM\0*")
        .pack($little ? 'V' : 'N', 8 + strlen($before))
        .$before
        .pack($little ? 'v' : 'n', count($entries))
        .implode('', $entries)
        .$after;
}

/**
 * One EXIF entry that holds a short number.
 */
function processorExifEntry(int $tag, int $value, bool $little): string
{
    return pack($little ? 'vvVvv' : 'nnNnn', $tag, 3, 1, $value, 0xFFFF);
}

it('reads which way up the picture is shown', function (string $exif, int $expected): void {
    $asset = processorAsset(processorJpeg($exif));
    processorSteps([], 'same', processorJpeg())->shouldReceive('normalize')->once()
        ->withArgs(fn (string $source, string $target, int $quality, ?array $cover, int $orientation): bool => $orientation === $expected)
        ->andReturn([]);
    $log = Log::spy();

    app(StoredImageProcessor::class)->process($asset);

    // A step that is given anything else fails, and the failure is logged
    $log->shouldNotHaveReceived('warning');
})->with(function (): Generator {
    foreach (['little end first' => true, 'big end first' => false] as $name => $little) {
        $entry = fn (int $value): string => processorExifEntry(0x0112, $value, $little);
        $other = processorExifEntry(0x0110, 5, $little);

        // The number each value stands for, where only 1 to 8 mean anything
        foreach ([0 => 1, 1 => 1, 2 => 2, 6 => 6, 8 => 8, 9 => 1] as $value => $expected) {
            yield "{$value}, {$name}" => [processorExif([$entry($value)], $little), $expected];
        }

        yield "after other values, {$name}" => [processorExif([$other, $other, $entry(6)], $little), 6];
        yield "only outside the list, {$name}" => [processorExif([$other], $little, $entry(6), $entry(6)), 1];
    }

    // The bytes in front of the list look like a value that says 3
    yield 'after what looks like a value' => [
        "II*\0".pack('V', 18).pack('vvVv', 0x0112, 3, 1, 3).pack('v', 1).processorExifEntry(0x0112, 6, true).pack('V', 0),
        6,
    ];
    yield 'no block' => ['', 1];
});

it('limits the size only in the configured containers', function (array $containers, ?array $expected): void {
    Config::set('image_reduction.containers', $containers);
    Config::set('image_reduction.width', 640);
    Config::set('image_reduction.height', 480);
    $asset = processorAsset(processorJpeg());
    processorSteps([], 'same', processorJpeg())->shouldReceive('normalize')->once()
        ->withArgs(fn (string $source, string $target, int $quality, ?array $cover): bool => $cover === $expected)
        ->andReturn([]);
    $log = Log::spy();

    app(StoredImageProcessor::class)->process($asset);

    $log->shouldNotHaveReceived('warning');
})->with([[['images'], [640, 480]], [['portraits'], null]]);

it('works in a private directory of its own', function (): void {
    $asset = processorAsset(processorJpeg());
    $directory = null;
    $mode = null;
    processorSteps([], 'same', processorJpeg())->shouldReceive('normalize')->once()
        ->andReturnUsing(function (string $source) use (&$directory, &$mode): array {
            $directory = dirname($source);
            $mode = fileperms($directory) & 0777;

            return [];
        });

    app(StoredImageProcessor::class)->process($asset);

    expect(str_starts_with((string) $directory, sys_get_temp_dir()))->toBeTrue()
        ->and(basename((string) $directory))->toMatch('/^image-processing-[0-9a-f]{16}$/')
        ->and(is_dir((string) $directory))->toBeFalse();

    // Windows does not keep these permissions
    if (PHP_OS_FAMILY !== 'Windows') {
        expect($mode)->toBe(0700);
    }
});
