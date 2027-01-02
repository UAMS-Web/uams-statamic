<?php

declare(strict_types=1);

use App\Tags\PictureWithAlt;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\Antlers;
use Statamic\Facades\AssetContainer;
use Tests\Support\StacheIsolatedTestCase;

// On StacheIsolatedTestCase because it persists a file-backed asset container:
// the per-process Stache root keeps it out of the shared content mirror, the
// asset-container leak class (UAMS-Web/uams-statamic-archive#1120; #536), as SeoMetaSocialImageTest does.
uses(StacheIsolatedTestCase::class);

covers(PictureWithAlt::class);

/**
 * The Image Bard set renders its `alt_override` as the image's alt text (#340).
 *
 * The peak-tools `picture` tag reads `alt` only from the asset, so the set
 * renders through `{{ picture_with_alt }}`, which applies a non-empty `alt`
 * parameter. Both builders are covered: the responsive `<img>` (JPEG) and the
 * SVG / GIF passthrough. Without an override the asset's own alt still renders,
 * and the asset itself is never modified.
 *
 * Mutation: 100% on App\Tags\PictureWithAlt (8 mutants), measured on macOS 26.5 (arm64) on 2026-11-26 with PHP 8.4.28 and Herd's Xdebug 3.5.3, without --covered-only, over this
 * file (UAMS-Web/uams-statamic#812). No mutant is annotated.
 *
 * @command  php artisan test --compact tests/Feature/Tags/PictureWithAltTagTest.php
 */
const PICTURE_ALT_DISK = 'picture_alt_probe';

const PICTURE_ALT_CONTAINER = 'picture_alt_probe';

beforeEach(function (): void {
    Storage::fake(PICTURE_ALT_DISK);

    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::make(PICTURE_ALT_CONTAINER);
    /** @var StatamicAssetContainer $container */
    $container = $container->disk(PICTURE_ALT_DISK);
    /** @var StatamicAssetContainer $container */
    $container = $container->title('Picture Alt Probe');
    $container->save();

    // Write a small JPEG for the responsive path
    $image = imagecreatetruecolor(40, 30);
    ob_start();
    imagejpeg($image);
    $bytes = (string) ob_get_clean();
    imagedestroy($image);
    Storage::disk(PICTURE_ALT_DISK)->put('photo.jpg', $bytes);

    // Write a small SVG for the passthrough path
    Storage::disk(PICTURE_ALT_DISK)->put(
        'mark.svg',
        '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="30"></svg>',
    );

    /** @var StatamicAssetContainer $found */
    $found = AssetContainer::find(PICTURE_ALT_CONTAINER);
    foreach (['photo.jpg', 'mark.svg'] as $path) {
        $asset = $found->makeAsset($path);
        $asset->set('alt', 'Asset alt text');
        $asset->save();
    }
});

afterEach(function (): void {
    $container = AssetContainer::find(PICTURE_ALT_CONTAINER);

    if ($container instanceof StatamicAssetContainer) {
        $container->delete();
    }
});

/**
 * The fixture asset at the given path.
 *
 * Named for this file: Pest declares helpers in the GLOBAL namespace.
 */
function pictureAltFixtureAsset(string $path): Asset
{
    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::find(PICTURE_ALT_CONTAINER);
    $asset = $container->asset($path);

    expect($asset)->toBeInstanceOf(Asset::class);

    /** @var Asset $asset */
    return $asset;
}

/**
 * Render the tag for the fixture asset with the given parameters.
 *
 * @param  array<string, mixed>  $params  Tag parameters besides `image`.
 */
function pictureAltRender(Asset $asset, array $params = []): string
{
    $tag = new PictureWithAlt;
    $tag->setContext([]);
    $tag->setParameters(['image' => $asset, 'lazy' => true] + $params);

    return $tag->index();
}

it('renders the override as the alt text', function (string $path): void {
    $html = pictureAltRender(pictureAltFixtureAsset($path), ['alt' => 'Placement alt text']);

    expect($html)->toContain('alt="Placement alt text."')
        ->and($html)->not->toContain('Asset alt text')
        ->and($html)->not->toContain('aria-hidden');
})->with(['responsive image' => 'photo.jpg', 'passthrough image' => 'mark.svg']);

it('renders the asset alt text when no override is given', function (string $path, ?string $alt): void {
    $html = pictureAltRender(pictureAltFixtureAsset($path), $alt === null ? [] : ['alt' => $alt]);

    expect($html)->toContain('alt="Asset alt text."');
})->with(['photo.jpg', 'mark.svg'])->with(['absent' => null, 'empty' => '', 'blank' => '   ']);

it('trims the override', function (): void {
    $html = pictureAltRender(pictureAltFixtureAsset('mark.svg'), ['alt' => '  Placement alt text  ']);

    expect($html)->toContain('alt="Placement alt text."');
});

it('leaves the asset alt text unchanged', function (): void {
    $asset = pictureAltFixtureAsset('photo.jpg');

    pictureAltRender($asset, ['alt' => 'Placement alt text']);

    expect($asset->get('alt'))->toBe('Asset alt text')
        ->and(pictureAltFixtureAsset('photo.jpg')->get('alt'))->toBe('Asset alt text');
});

it('renders the Image set override as the alt text, falling back to the asset alt', function (?string $override, string $expected): void {
    // Render trusted: the user-content sandbox blocks tags outright (UAMS-Web/uams-statamic-archive#2040)
    $html = (string) Antlers::parse('{{ partial:sets/image }}', [
        'image' => pictureAltFixtureAsset('photo.jpg'),
        'alt_override' => $override,
        'crop' => '',
        'align' => 'aligncenter',
    ], true);

    expect($html)->toContain('<picture>')
        ->and($html)->toContain($expected);
})->with([
    'override' => ['Placement alt text', 'alt="Placement alt text."'],
    'no override' => [null, 'alt="Asset alt text."'],
]);

it('prints the picture at the width it is given, with the height that keeps its proportions', function (string $path, string $class): void {
    $html = pictureAltRender(pictureAltFixtureAsset($path), ['width' => 200, 'class' => $class]);

    expect($html)->toContain("\n        width=\"200\"")
        ->and($html)->toContain("\n        height=\"150\"")
        ->and($html)->not->toContain('width="40"')
        ->and($html)->not->toContain('height="30"');
})->with(['responsive image' => ['photo.jpg', 'a'], 'passthrough image' => ['mark.svg', 'b']]);

it('reads the width from a string of digits', function (): void {
    $html = pictureAltRender(pictureAltFixtureAsset('photo.jpg'), ['width' => '120']);

    expect($html)->toContain('width="120"')->and($html)->toContain('height="90"');
});

it('takes the height from the aspect ratio when there is one', function (): void {
    $html = pictureAltRender(pictureAltFixtureAsset('photo.jpg'), ['width' => 160, 'aspect_ratio' => '16/9']);

    expect($html)->toContain('width="160"')->and($html)->toContain('height="90"');
});

it('prints the picture as before without a usable width', function (string $path, mixed $width): void {
    $asset = pictureAltFixtureAsset($path);

    $plain = pictureAltRender($asset);
    $given = pictureAltRender($asset, ['width' => $width]);

    expect($given)->toBe($plain)
        ->and($given)->toContain('width="40"');
})->with(['photo.jpg', 'mark.svg'])->with([
    'empty' => '',
    'zero' => 0,
    'zero text' => '0',
    'negative' => -5,
    'negative text' => '-5',
    'decimal text' => '12.5',
    'text' => 'wide',
    'unit' => '200px',
    'null' => null,
]);
