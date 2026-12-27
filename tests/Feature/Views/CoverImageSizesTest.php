<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\Antlers;
use Statamic\Facades\AssetContainer;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

/**
 * Tests that resources/views/layout/page-header/_cover-image.antlers.html offers a photo in
 * several widths with its dimensions, and sends an SVG or GIF as it is
 * (UAMS-Web/uams-statamic#2576).
 *
 * Rendered trusted, because the `{{ glide }}` tag does not run in the user-content sandbox.
 *
 * @command  php artisan test --compact tests/Feature/Views/CoverImageSizesTest.php
 */
const COVER_SIZES_DISK = 'cover_sizes_probe';

const COVER_SIZES_CONTAINER = 'cover_sizes_probe';

beforeEach(function (): void {
    Storage::fake(COVER_SIZES_DISK, ['url' => '/cover-sizes-probe']);

    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::make(COVER_SIZES_CONTAINER);
    /** @var StatamicAssetContainer $container */
    $container = $container->disk(COVER_SIZES_DISK);
    $container->save();
});

afterEach(function (): void {
    $container = AssetContainer::find(COVER_SIZES_CONTAINER);

    if ($container instanceof StatamicAssetContainer) {
        $container->delete();
    }
});

/**
 * The file contents of a 1600 by 900 image.
 */
function coverSizesImage(string $extension): string
{
    if ($extension === 'svg') {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900" viewBox="0 0 1600 900"></svg>';
    }

    $image = imagecreatetruecolor(1600, 900);
    ob_start();
    $extension === 'gif' ? imagegif($image) : imagejpeg($image);

    return (string) ob_get_clean();
}

/**
 * The cover image partial's output for an uploaded file.
 */
function coverSizesHtml(string $file): string
{
    Storage::disk(COVER_SIZES_DISK)->put($file, coverSizesImage(strtolower(pathinfo($file, PATHINFO_EXTENSION))));

    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::find(COVER_SIZES_CONTAINER);
    $container->makeAsset($file)->save();
    $asset = $container->asset($file);

    if (! $asset instanceof Asset) {
        throw new RuntimeException("The fixture asset {$file} was not created.");
    }

    return (string) Antlers::parse('{{ partial:layout/page-header/cover-image }}', [
        'cover_image' => $asset->toAugmentedArray(),
        'cover_image_alt_text_override' => 'The bridge of the Enterprise',
        'cover_image_caption_override' => null,
    ], true);
}

it('offers a photo in several widths and never enlarges it', function (string $file): void {
    $html = coverSizesHtml($file);

    // Each candidate is a resized copy of the width it is announced with
    expect(preg_match('/srcset="([^"]+)"/', $html, $srcset))->toBe(1);
    $widths = [];
    foreach (explode(', ', $srcset[1] ?? '') as $candidate) {
        expect(preg_match('/^(\S+) (\d+)w$/', $candidate, $part))->toBe(1);
        expect($part[1] ?? '')->toContain('w='.($part[2] ?? ''))->toContain('fit=max');
        $widths[] = (int) ($part[2] ?? 0);
    }

    expect($widths)->toBe([480, 768, 1024, 1280, 1680, 2040]);
    expect($html)->toMatch('/\ssrc="[^"]+w=1024[^"]*"/')->toContain('sizes="');
})->with(['cover.jpg', 'COVER.JPG'])->coversNothing();

it('sends an SVG or GIF as it is', function (string $file): void {
    expect(coverSizesHtml($file))
        ->toMatch('#\ssrc="[^"?]*'.preg_quote($file, '#').'"#')
        ->not->toContain('srcset=');
})->with(['cover.svg', 'cover.gif'])->coversNothing();

it('prints the size of the image, so that the text below it does not move', function (string $file): void {
    expect(coverSizesHtml($file))
        ->toContain('width="1600" height="900"')
        ->toContain('alt="The bridge of the Enterprise"')
        ->toContain('loading="eager"');
})->with(['cover.jpg', 'cover.svg', 'cover.gif'])->coversNothing();
