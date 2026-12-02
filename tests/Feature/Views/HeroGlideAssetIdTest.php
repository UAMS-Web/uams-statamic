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
 * Tests that resources/views/layout/page-header/_hero-content.antlers.html passes each hero
 * image to `{{ glide }}` by asset ID (UAMS-Web/uams-statamic#1700).
 *
 * Given a relative URL, Glide resolves the current site first by walking every configured
 * site URL, and the hero made fifteen such calls per slide. Given an asset ID it resolves the
 * asset directly. For an asset in a public container the rendered URLs are the same either
 * way, because Glide maps the asset's URL back to the asset, so the first two tests guard the
 * template source. The third renders a fixture asset on a faked disk, whose URL Glide does not
 * map back to the asset, so only the by-ID call gives the by-asset URL and the test fails when
 * a call goes back to `:url`.
 *
 * Rendered trusted: `Antlers::parse()` defaults to the user-content sandbox, where the
 * `{{ glide }}` tag does not run at all (UAMS-Web/uams-statamic-archive#2040).
 *
 * @command  php artisan test --compact tests/Feature/Views/HeroGlideAssetIdTest.php
 */
const HERO_GLIDE_DISK = 'hero_glide_probe';

const HERO_GLIDE_CONTAINER = 'hero_glide_probe';

beforeEach(function (): void {
    Storage::fake(HERO_GLIDE_DISK);

    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::make(HERO_GLIDE_CONTAINER);
    /** @var StatamicAssetContainer $container */
    $container = $container->disk(HERO_GLIDE_DISK);
    /** @var StatamicAssetContainer $container */
    $container = $container->title('Hero Glide Probe');
    $container->save();

    $image = imagecreatetruecolor(1600, 900);
    ob_start();
    imagejpeg($image);
    $bytes = (string) ob_get_clean();
    imagedestroy($image);

    Storage::disk(HERO_GLIDE_DISK)->put('hero.jpg', $bytes);

    /** @var StatamicAssetContainer $found */
    $found = AssetContainer::find(HERO_GLIDE_CONTAINER);
    $found->makeAsset('hero.jpg')->save();
});

afterEach(function (): void {
    $container = AssetContainer::find(HERO_GLIDE_CONTAINER);

    if ($container instanceof StatamicAssetContainer) {
        $container->delete();
    }
});

/**
 * The hero template source.
 */
function heroGlideTemplate(): string
{
    return (string) file_get_contents(resource_path('views/layout/page-header/_hero-content.antlers.html'));
}

/**
 * The fixture asset's augmented array, the shape an `assets` field gives the template.
 *
 * @return array<array-key, mixed>
 */
function heroGlideFixtureImage(): array
{
    /** @var StatamicAssetContainer $container */
    $container = AssetContainer::find(HERO_GLIDE_CONTAINER);
    $asset = $container->asset('hero.jpg');

    if (! $asset instanceof Asset) {
        throw new RuntimeException('The '.HERO_GLIDE_CONTAINER.' fixture asset was not created.');
    }

    $augmented = $asset->toAugmentedArray();

    return is_array($augmented) ? $augmented : [];
}

it('passes every hero image to glide by asset id and none by url', function (): void {
    $template = heroGlideTemplate();

    // Every glide call in the template, whatever it is given.
    preg_match_all('/\{\{\s*glide\s+:src="([^"]+)"/', $template, $calls);

    // Fifteen calls: two widths for each of seven sources, and the fallback img.
    expect($calls[1])->toHaveCount(15);

    foreach ($calls[1] as $source) {
        expect($source)->toMatch('/^\$image_(desktop|tablet|mobile):id$/');
    }

    expect($template)->not->toMatch('/glide\s+:src="[^"]*:url"/');
});

it('keeps every width, height and focal crop of the hero glide calls', function (): void {
    preg_match_all('/glide :src="\$image_(\w+):id" w="(\d+)" h="(\d+)" fit="([a-z_]+)"/', heroGlideTemplate(), $calls, PREG_SET_ORDER);

    $sizes = array_map(fn (array $call): string => "{$call[1]} {$call[2]}x{$call[3]} {$call[4]}", $calls);

    // The sizes before the change, in template order.
    expect($sizes)->toBe([
        'desktop 1435x768 crop_focal', 'desktop 2870x1536 crop_focal',
        'desktop 1076x576 crop_focal', 'desktop 2152x1152 crop_focal',
        'desktop 841x450 crop_focal', 'desktop 1682x900 crop_focal',
        'desktop 673x360 crop_focal', 'desktop 1346x720 crop_focal',
        'tablet 578x409 crop_focal', 'tablet 1156x818 crop_focal',
        'mobile 768x432 crop_focal', 'mobile 1536x864 crop_focal',
        'mobile 576x324 crop_focal', 'mobile 1152x648 crop_focal',
        'tablet 455x256 crop_focal',
    ]);
});

it('renders the hero images as by-asset glide urls', function (): void {
    $image = heroGlideFixtureImage();

    $html = (string) Antlers::parse('{{ partial:layout/page-header/hero-content }}', [
        'header_hero' => [[
            'heading' => 'Slide',
            'body' => 'Body',
            'button_text' => 'Learn more',
            'button_url' => 'https://example.test/',
            'image_desktop' => $image,
            'background_color' => 'red',
        ]],
    ], true);

    preg_match_all('/(?:src|srcset)="([^"]+)"/', $html, $attributes);
    $urls = [];
    foreach ($attributes[1] as $value) {
        foreach (preg_split('/\s*,\s*/', $value) ?: [] as $part) {
            $urls[] = (string) strtok(trim($part), ' ');
        }
    }

    // Fifteen image urls, each the by-asset form for the fixture asset.
    $prefix = '/img/asset/'.rtrim(strtr(base64_encode(HERO_GLIDE_CONTAINER.'/hero.jpg'), '+/', '-_'), '=');
    expect($urls)->toHaveCount(15);

    foreach ($urls as $url) {
        expect($url)->toStartWith($prefix.'/hero.jpg?');
    }

    expect($html)->toContain('w=455&h=256');
});
