<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Tests\TestCase;
use UAMSWebAetherKnowledgeBase\Services\ComputedFields\Registration\KnowledgeBaseCollectionComputedsRegistrar;
use UAMSWebAetherKnowledgeBase\Services\KnowledgeBase\KnowledgeBaseComputedFieldsService;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * Mutation: tracked under KnowledgeBaseCollectionComputedsRegistrar (--covered-only).
 *
 * @command  php artisan test --compact tests/Feature/Services/ComputedFields/Registration/KnowledgeBaseCollectionComputedsRegistrarTest.php
 */
it('registers the five knowledge_bases computeds and the ancestor field map', function (): void {
    $service = Mockery::mock(KnowledgeBaseComputedFieldsService::class);

    // The ancestor-inherited configuration computeds are registered via the service,
    // not Collection::computed, so assert that delegation happens exactly once.
    $service->shouldReceive('registerKnowledgeBaseComputedFieldsFromAncestor')->once();

    $captured = [];
    $callCount = 0;
    Collection::shouldReceive('computed')->andReturnUsing(
        function (mixed $collection, string $handle) use (&$captured, &$callCount): void {
            $callCount++;
            $captured[$handle] = $collection;
        }
    );

    (new KnowledgeBaseCollectionComputedsRegistrar($service))->register();

    // The sitemap-inclusion computed is the site's, registered through its collection
    // extensions by KnowledgeBaseServiceProvider (#1619), leaving five.
    $expectedHandles = [
        'ancestor_restriction_enabled',
        'has_descendant_articles',
        'has_displayable_subtopics',
        'direct_subtopic_count',
        'direct_article_count',
    ];

    // Exactly one registration per handle (a duplicate would collapse in the keyed map).
    expect($callCount)->toBe(count($expectedHandles))
        ->and(array_keys($captured))->toEqualCanonicalizing($expectedHandles);

    // Every structural computed targets the knowledge_bases collection.
    foreach ($expectedHandles as $handle) {
        expect($captured[$handle])->toBe('knowledge_bases');
    }
});

it('delegates each structural computed to the resolver on the injected service', function (): void {
    $service = Mockery::mock(KnowledgeBaseComputedFieldsService::class);
    $service->shouldReceive('registerKnowledgeBaseComputedFieldsFromAncestor');

    $entry = Mockery::mock(Entry::class);

    // Each captured callback must forward the entry to its matching resolver.
    $service->shouldReceive('resolveHasDescendantArticles')->once()->with($entry)->andReturn(true);
    $service->shouldReceive('resolveDirectSubtopicCount')->once()->with($entry)->andReturn(4);

    $captured = [];
    Collection::shouldReceive('computed')->andReturnUsing(
        function (mixed $collection, string $handle, callable $callback) use (&$captured): void {
            $captured[$handle] = $callback;
        }
    );

    (new KnowledgeBaseCollectionComputedsRegistrar($service))->register();

    expect(($captured['has_descendant_articles'])($entry, null))->toBeTrue()
        ->and(($captured['direct_subtopic_count'])($entry, null))->toBe(4);
});
