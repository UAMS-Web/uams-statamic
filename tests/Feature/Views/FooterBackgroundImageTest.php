<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\Antlers;
use Statamic\Facades\AssetContainer;
use Statamic\Fields\Field;
use Tests\Support\StacheIsolatedTestCase;

uses(StacheIsolatedTestCase::class);

const FOOTER_BACKGROUND_DISK = 'footer_glide_probe';

beforeEach(function (): void {
    Storage::fake(FOOTER_BACKGROUND_DISK);

    $container = mustBe(StatamicAssetContainer::class, AssetContainer::make(FOOTER_BACKGROUND_DISK), 'the footer asset container');
    $container->disk(FOOTER_BACKGROUND_DISK);
    $container->title('Footer background image test');
    $container->save();
});

afterEach(function (): void {
    $container = AssetContainer::find(FOOTER_BACKGROUND_DISK);

    if ($container instanceof StatamicAssetContainer) {
        $container->delete();
    }
});

function renderFooterBackgroundImage(?string $imagePath): string
{
    $field = new Field('global_footer_background_image', [
        'type' => 'assets',
        'container' => FOOTER_BACKGROUND_DISK,
        'max_files' => 1,
    ]);
    $field->setValue($imagePath);
    $augmentedField = mustBe(Field::class, $field->augment(), 'the augmented footer image field');

    return (string) Antlers::parse('{{ partial:layout/footer/footer }}', [
        'uams_multisite_settings' => [
            'global_footer_background_image' => $augmentedField->value(),
        ],
    ], true);
}

it('renders all fourteen footer crops from the saved image ID', function (): void {
    $container = mustBe(StatamicAssetContainer::class, AssetContainer::find(FOOTER_BACKGROUND_DISK), 'the footer asset container');

    $image = mustBe(GdImage::class, imagecreatetruecolor(40, 30), 'the footer fixture image');
    ob_start();
    imagejpeg($image);
    Storage::disk(FOOTER_BACKGROUND_DISK)->put('background.jpg', (string) ob_get_clean());

    $asset = $container->makeAsset('background.jpg');
    $asset->set('focus', '51-70-1');
    $asset->save();

    // This disk has no public URL mapping, so a URL lookup cannot recover the saved asset.
    $html = renderFooterBackgroundImage('background.jpg');

    expect($html)->toContain('.site-footer:before');
    preg_match_all('/--bg-([a-z0-9-]+):\s*url\("([^"]+)"\);/', $html, $crops, PREG_SET_ORDER);
    expect($crops)->toHaveCount(14);

    $encodedAsset = rtrim(strtr(base64_encode(FOOTER_BACKGROUND_DISK.'/background.jpg'), '+/', '-_'), '=');
    $sizes = [];
    foreach ($crops as [, $size, $url]) {
        expect(parse_url($url, PHP_URL_PATH))->toBe('/img/asset/'.$encodedAsset.'/background.jpg');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        expect($params)->toHaveKeys(['w', 'h', 'fit'])
            ->and($params['fit'])->toBe('crop-51-70-1');

        $sizes[$size] = [$params['w'], $params['h']];
    }

    expect($sizes)->toBe([
        'xxs' => ['670', '670'], 'xxs-2x' => ['1340', '1340'],
        'xs' => ['767', '650'], 'xs-2x' => ['1534', '1300'],
        'sm' => ['992', '372'], 'sm-2x' => ['1984', '744'],
        'md' => ['1200', '450'], 'md-2x' => ['2400', '900'],
        'lg' => ['1500', '563'], 'lg-2x' => ['3000', '1125'],
        'xl' => ['1921', '720'], 'xl-2x' => ['3842', '1441'],
        'xxl' => ['2560', '960'], 'xxl-2x' => ['5120', '1920'],
    ]);
})->coversNothing();

it('renders the footer without a background style when no image is saved', function (): void {
    expect(renderFooterBackgroundImage(null))
        ->toContain('<footer id="site-footer"')
        ->not->toContain('.site-footer:before')
        ->not->toContain('--bg-');
})->coversNothing();
