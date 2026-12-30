<?php

declare(strict_types=1);

namespace App\Services\ComputedFields\Registration;

use App\Statamic\Eloquent\Assets\Asset as AppEloquentStatamicAsset;
use App\Support\Statamic\Assets\Images\AugmentedAsset as ImagesAugmentedAsset;
use App\Support\Statamic\Assets\Logos\AugmentedAsset as LogosAugmentedAsset;
use App\Support\Statamic\Assets\LogosUnrestricted\AugmentedAsset as LogosUnrestrictedAugmentedAsset;
use UAMSWeb\Aether\Shared\Assets\AugmentedAssetHook;
use UAMSWeb\Aether\Shared\Assets\GenericAugmentedAssetWithCredit;
use UAMSWebAetherPosts\Support\Statamic\Assets\NewsReleases\AugmentedAsset as NewsReleasesAugmentedAsset;

/**
 * Registers Statamic asset augmented pipeline hooks for logos containers, the
 * image containers' editors-only fields, the news_releases usage indicator, and the computed `credit_text` fallback pipeline.
 */
final class AugmentedAssetComputedPipelinesRegistrar
{
    /**
     * Register all asset augmented pipeline hooks used by computed asset fields.
     */
    public function register(): void
    {
        // Resolve the asset classes every hook registers on
        $assetClasses = self::assetClasses();

        // Register the logos_unrestricted container augmented pipeline
        AugmentedAssetHook::registerPipelineHook(
            AugmentedAssetHook::pipelineHook(
                'logos_unrestricted',
                LogosUnrestrictedAugmentedAsset::class
            ),
            $assetClasses
        );

        // Register the news_releases container augmented pipeline (UAMS-Web/uams-statamic-archive#1376): the
        // computed in_use / used_by usage indicator from the news_release_entry link. `aether-posts`
        // registers it on the default asset classes only, and Statamic keys hooks by exact class, so
        // the site registers it on its own Eloquent asset class (#1819)
        AugmentedAssetHook::registerPipelineHook(
            AugmentedAssetHook::pipelineHook(
                'news_releases',
                NewsReleasesAugmentedAsset::class
            ),
            [AppEloquentStatamicAsset::class]
        );

        // Register the logos container augmented pipeline
        AugmentedAssetHook::registerPipelineHook(
            AugmentedAssetHook::pipelineHook(
                'logos',
                LogosAugmentedAsset::class
            ),
            $assetClasses
        );

        // Register the image containers' pipelines, which hide the fields only editors may see
        foreach (ImagesAugmentedAsset::CONTAINERS as $container) {
            AugmentedAssetHook::registerPipelineHook(
                AugmentedAssetHook::pipelineHook(
                    $container,
                    ImagesAugmentedAsset::class
                ),
                $assetClasses
            );
        }

        // Register the generic credit-text fallback pipeline for other containers
        AugmentedAssetHook::registerPipelineHook(
            AugmentedAssetHook::creditTextFallbackPipelineHook(
                GenericAugmentedAssetWithCredit::class
            ),
            $assetClasses
        );
    }

    /**
     * The asset classes every hook registers on: the shared default list
     * (Statamic's `Asset` and the Eloquent driver's `Asset`) plus the app's own
     * Eloquent `Asset`, which the shared package does not know about.
     *
     * @return list<class-string> The concrete asset classes to hook
     */
    public static function assetClasses(): array
    {
        // Append the app's Eloquent asset class to the shared default list
        return [...AugmentedAssetHook::defaultAssetClasses(), AppEloquentStatamicAsset::class];
    }
}
