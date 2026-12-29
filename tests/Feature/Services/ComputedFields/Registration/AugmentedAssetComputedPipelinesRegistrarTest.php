<?php

declare(strict_types=1);

use App\Services\ComputedFields\Registration\AugmentedAssetComputedPipelinesRegistrar;
use App\Statamic\Eloquent\Assets\Asset as AppEloquentStatamicAsset;
use App\Support\Statamic\Assets\Images\AugmentedAsset as ImagesAugmentedAsset;
use App\Support\Statamic\Assets\Logos\AugmentedAsset as LogosAugmentedAsset;
use App\Support\Statamic\Assets\LogosUnrestricted\AugmentedAsset as LogosUnrestrictedAugmentedAsset;
use Illuminate\Support\Collection;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Assets\Asset as StatamicAsset;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Contracts\Assets\AssetContainer as AssetContainerContract;
use Statamic\Contracts\Data\Augmented as AugmentedContract;
use Statamic\Eloquent\Assets\Asset as EloquentStatamicAsset;
use Tests\TestCase;
use UAMSWeb\Aether\Shared\Assets\GenericAugmentedAssetWithCredit;
use UAMSWebAetherPosts\Support\Statamic\Assets\NewsReleases\AugmentedAsset as NewsReleasesAugmentedAsset;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(AugmentedAssetComputedPipelinesRegistrar::class);

/**
 * The `augmented` hooks currently registered on one asset class, the base Statamic Asset class by default.
 *
 * @param  class-string  $class  The asset class whose hooks to read.
 * @return list<Closure>
 */
function assetPipelineAugmentedHooks(string $class = StatamicAsset::class): array
{
    $hooks = mustBe(Collection::class, app('statamic.hooks'), 'the statamic.hooks registry');
    $classHooks = mustBe(Collection::class, $hooks->get($class, collect()), 'the Asset hooks');

    $augmented = mustBe(Collection::class, $classHooks->get('augmented', collect()), 'the Asset augmented hooks');

    return array_values(array_map(
        fn (mixed $hook): Closure => mustBe(Closure::class, $hook, 'an augmented hook'),
        $augmented->all()
    ));
}

/**
 * Run one hook as Statamic does: bound to an asset in the given container.
 */
function runAssetPipelineHook(Closure $hook, string $containerHandle, mixed $augmented): mixed
{
    $container = Mockery::mock(AssetContainerContract::class);
    $container->shouldReceive('handle')->andReturn($containerHandle);

    $asset = Mockery::mock(AssetContract::class);
    $asset->shouldReceive('container')->andReturn($container);

    $bound = mustBe(Closure::class, $hook->bindTo($asset, $asset), 'the bound hook');

    return $bound($augmented, static fn (mixed $passable): mixed => $passable);
}

/**
 * @covers \App\Services\ComputedFields\Registration\AugmentedAssetComputedPipelinesRegistrar
 *
 * @command php artisan test --compact tests/Feature/Services/ComputedFields/Registration/AugmentedAssetComputedPipelinesRegistrarTest.php
 */
it('registers the six container pipelines in order, then the credit-text fallback, on the app\'s Asset class', function (): void {
    $before = count(assetPipelineAugmentedHooks(AppEloquentStatamicAsset::class));

    (new AugmentedAssetComputedPipelinesRegistrar)->register();

    $added = array_slice(assetPipelineAugmentedHooks(AppEloquentStatamicAsset::class), $before);

    expect($added)->toHaveCount(7);

    // Each container hook swaps in its own wrapper for its own container only.
    $containers = [
        ['logos_unrestricted', LogosUnrestrictedAugmentedAsset::class],
        ['news_releases', NewsReleasesAugmentedAsset::class],
        ['logos', LogosAugmentedAsset::class],
        ['images', ImagesAugmentedAsset::class],
        ['portraits', ImagesAugmentedAsset::class],
        ['portraits_wide', ImagesAugmentedAsset::class],
    ];

    foreach ($containers as $index => [$handle, $class]) {
        $original = Mockery::mock(AugmentedContract::class);

        expect(runAssetPipelineHook($added[$index], $handle, $original))->toBeInstanceOf($class)
            ->and(runAssetPipelineHook($added[$index], 'files', $original))->toBe($original);
    }

    // The last hook is the fallback: any container, any non-credit payload.
    expect(runAssetPipelineHook($added[6], 'files', Mockery::mock(AugmentedContract::class)))
        ->toBeInstanceOf(GenericAugmentedAssetWithCredit::class);
});

it('registers the logos, image and credit pipelines on every Asset class, and the news_releases pipeline on the app\'s alone (#1819)', function (): void {
    $countFor = static function (string $class): int {
        $hooks = mustBe(Collection::class, app('statamic.hooks'), 'the statamic.hooks registry');
        $classHooks = mustBe(Collection::class, $hooks->get($class, collect()), "the {$class} hooks");

        return mustBe(Collection::class, $classHooks->get('augmented', collect()), "the {$class} augmented hooks")->count();
    };

    $classes = [StatamicAsset::class, EloquentStatamicAsset::class, AppEloquentStatamicAsset::class];
    $before = array_map($countFor, $classes);

    (new AugmentedAssetComputedPipelinesRegistrar)->register();

    // `aether-posts` registers news_releases on Statamic's and the Eloquent driver's classes
    expect(AugmentedAssetComputedPipelinesRegistrar::assetClasses())->toBe($classes)
        ->and(array_map($countFor, $classes))->toBe([$before[0] + 6, $before[1] + 6, $before[2] + 7]);
});

it('gives every Asset class exactly one news_releases pipeline once the app has booted (#1819)', function (): void {
    // `aether-posts` covers Statamic's and the Eloquent driver's classes; Statamic keys hooks by exact
    // class, so the app's class is covered only by the site's registrar
    $counts = [];
    foreach ([StatamicAsset::class, EloquentStatamicAsset::class, AppEloquentStatamicAsset::class] as $class) {
        $counts[] = count(array_filter(
            assetPipelineAugmentedHooks($class),
            static fn (Closure $hook): bool => runAssetPipelineHook($hook, 'news_releases', Mockery::mock(AugmentedContract::class)) instanceof NewsReleasesAugmentedAsset,
        ));
    }

    expect($counts)->toBe([1, 1, 1]);
});
