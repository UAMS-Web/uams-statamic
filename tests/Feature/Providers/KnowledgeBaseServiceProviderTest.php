<?php

declare(strict_types=1);

use App\Providers\KnowledgeBaseServiceProvider;
use App\Services\ComputedFields\Registration\SitemapInclusionComputedsRegistrar;
use App\Services\OrphanedAncestors\OrphanedAncestorResolver;
use App\Services\OrphanedAncestors\OrphanedAncestorResult;
use App\Support\Collections\CollectionExtensions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry;
use Tests\TestCase;
use UAMSWeb\Aether\Shared\Entries\EntryClassRegistry;
use UAMSWebAetherKnowledgeBase\Entries\KnowledgeBaseEntry;
use UAMSWebAetherKnowledgeBase\Services\KnowledgeBase\KnowledgeBaseMountUriRefresher;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(KnowledgeBaseServiceProvider::class);

/**
 * `KnowledgeBaseServiceProvider` registers the site's half of the `knowledge_bases`
 * collection that `uams-web/aether-knowledge-base` serves (#1619): the sitemap inclusion
 * rule, which reads the site's orphaned-ancestor resolver. The add-on registers its own
 * entry class on `aether-shared`'s registry (#1653); the first case checks that the site
 * reads that registration.
 *
 * @command  php artisan test --compact tests/Feature/Providers/KnowledgeBaseServiceProviderTest.php
 */
it('reads the entry class the add-on registers for knowledge_bases', function (): void {
    $registry = $this->app->make(EntryClassRegistry::class);

    expect($registry->classFor(KnowledgeBaseServiceProvider::COLLECTION))->toBe(KnowledgeBaseEntry::class)
        ->and($registry->classes())->toContain(KnowledgeBaseEntry::class)
        ->and(config('cache.serializable_classes'))->toContain(KnowledgeBaseEntry::class);
});

it('keeps the add-on sharing one URI refresher across every resolution', function (): void {
    $first = $this->app->make(KnowledgeBaseMountUriRefresher::class);

    expect($this->app->isShared(KnowledgeBaseMountUriRefresher::class))->toBeTrue()
        ->and($this->app->make(KnowledgeBaseMountUriRefresher::class))->toBe($first);
});

it('gates the sitemap rule on the orphaned-ancestor redirect and the editor toggle', function (): void {
    $resolver = Mockery::mock(OrphanedAncestorResolver::class);
    $this->app->instance(OrphanedAncestorResolver::class, $resolver);

    $rule = $this->app->make(CollectionExtensions::class)->sitemapInclusionRules()[KnowledgeBaseServiceProvider::COLLECTION];
    $toggle = SitemapInclusionComputedsRegistrar::EDITOR_TOGGLE_HANDLE;

    // Orphaned (non-null redirect result) is excluded, even with the toggle explicitly on
    $orphaned = Mockery::mock(Entry::class);
    $orphaned->shouldReceive('value')->with($toggle)->andReturn(true);
    $resolver->shouldReceive('resolve')->with($orphaned)
        ->andReturn(new OrphanedAncestorResult('/kb/parent', 'Hidden Topic'));

    // A fully published lineage with the toggle absent is included
    $included = Mockery::mock(Entry::class);
    $included->shouldReceive('value')->with($toggle)->andReturn(null);
    $resolver->shouldReceive('resolve')->with($included)->andReturnNull();

    // Not orphaned, but the editor opted out, is excluded
    $optedOut = Mockery::mock(Entry::class);
    $optedOut->shouldReceive('value')->with($toggle)->andReturn(false);
    $resolver->shouldReceive('resolve')->with($optedOut)->andReturnNull();

    expect($rule($orphaned, null))->toBeFalse()
        ->and($rule($included, null))->toBeTrue()
        ->and($rule($optedOut, null))->toBeFalse();
});
