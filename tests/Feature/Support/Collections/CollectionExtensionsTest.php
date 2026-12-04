<?php

declare(strict_types=1);

use App\Jobs\ApplyScheduledPublishing;
use App\Services\ComputedFields\Registration\DocumentTitleComputedsRegistrar;
use App\Services\ComputedFields\Registration\SitemapInclusionComputedsRegistrar;
use App\Support\Collections\CollectionExtensions;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Tests\TestCase;
use UAMSWeb\Aether\People\Support\PeopleCollection;

uses(TestCase::class);

/**
 * Tests the registration point through which a package adds collection behavior to site core (UAMS-Web/uams-statamic-archive#3180).
 *
 * The `people` collection registers its sitemap inclusion rule, document title and scheduled
 * publishing through it, and each consumer reads whatever is registered rather than a
 * named collection. A collection registered here as `widgets` stands in for one a package adds.
 *
 * The entry class each collection is built as moved to `aether-shared`'s `EntryClassRegistry`
 * (#1653); `tests/Feature/Entries/EntryClassRegistryBindingTest.php` covers how the site reads it.
 *
 * One equivalent is annotated in the class: `TrueToFalse` on the `in_array()` strict flag in
 * `scheduledPublishing()`, since the needle and every element are strings.
 *
 * @covers \App\Support\Collections\CollectionExtensions
 * @covers \UAMSWeb\Aether\People\Support\PeopleCollection
 * @covers \App\Providers\PeopleCollectionServiceProvider
 *
 * @command  php artisan test --compact tests/Feature/Support/Collections/CollectionExtensionsTest.php
 */
it('reads the people collection handle from config', function (): void {
    expect(PeopleCollection::handle())->toBe('people');

    config()->set('people.collection', 'staff');

    expect(PeopleCollection::handle())->toBe('staff');
});

it('resolves one registry for the whole application', function (): void {
    expect(app(CollectionExtensions::class))->toBe(app(CollectionExtensions::class));
});

it('registers the people and knowledge base behavior through the extension point', function (): void {
    $extensions = app(CollectionExtensions::class);

    expect(array_keys($extensions->sitemapInclusionRules()))->toBe(['people', 'knowledge_bases'])
        ->and(array_keys($extensions->documentTitles()))->toBe(['people'])
        ->and($extensions->scheduledPublishingCollections())->toBe(['people']);
});

it('registers a registered sitemap rule and document title on that collection', function (): void {
    $extensions = app(CollectionExtensions::class);
    $rule = fn (Entry $entry, mixed $_stored): bool => false;
    $title = fn (Entry $entry): string => 'Widget';
    $extensions->sitemapInclusionRule('widgets', $rule);
    $extensions->documentTitle('widgets', $title);

    $captured = [];
    Collection::shouldReceive('computed')->andReturnUsing(
        function (string $collection, string $handle, Closure $callback) use (&$captured): void {
            $captured[$collection.'.'.$handle] = $callback;
        }
    );

    app(SitemapInclusionComputedsRegistrar::class)->register();
    app(DocumentTitleComputedsRegistrar::class)->register();

    expect($captured['widgets.'.SitemapInclusionComputedsRegistrar::INCLUDE_HANDLE])->toBe($rule)
        ->and($captured['widgets.document_title'])->toBe($title)
        ->and($captured)->toHaveKeys([
            'people.'.SitemapInclusionComputedsRegistrar::INCLUDE_HANDLE,
            'people.document_title',
            'clinical_locations.document_title',
        ]);
});

it('schedules the registered collections ahead of the site\'s own, once each', function (): void {
    $extensions = app(CollectionExtensions::class);
    $extensions->scheduledPublishing('widgets');
    $extensions->scheduledPublishing('widgets');
    $extensions->scheduledPublishing('pages');

    expect(ApplyScheduledPublishing::collections())->toBe(['people', 'widgets', 'pages']);
});
