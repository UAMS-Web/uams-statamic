<?php

declare(strict_types=1);

use App\Services\ComputedFields\Registration\DocumentTitleComputedsRegistrar;
use App\Support\Collections\CollectionExtensions;
use Statamic\Entries\Entry;
use Tests\TestCase;
use UAMSWeb\Aether\People\Support\PeopleCollection;
use UAMSWeb\Aether\Seo\Titles\DocumentTitles;

uses(TestCase::class);

covers(CollectionExtensions::class, DocumentTitleComputedsRegistrar::class);

/**
 * Tests the registration point through which a package adds collection behavior to site core (UAMS-Web/uams-statamic-archive#3180).
 *
 * The `people` collection registers its document title through it, and the consumer reads
 * whatever is registered rather than a named collection. Sitemap inclusion rules are registered
 * on `aether-seo`'s `SitemapInclusionRules` instead (UAMS-Web/uams-statamic#2324). A collection registered here as `widgets` stands in for one a package adds.
 *
 * The entry class each collection is built as moved to `aether-shared`'s `EntryClassRegistry`
 * (#1653); `tests/Feature/Entries/EntryClassRegistryBindingTest.php` covers how the site reads it.
 *
 * Taking part in scheduled publishing moved to `aether-publishing` (#2003);
 * `tests/Feature/Publishing/PublishingAddonWiringTest.php` covers it.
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

it('registers the people document title through the extension point', function (): void {
    expect(array_keys(app(CollectionExtensions::class)->documentTitles()))->toBe(['people']);
});

it('hands a registered document title to the add-on title registry', function (): void {
    $title = fn (Entry $entry): string => 'Widget';
    app(CollectionExtensions::class)->documentTitle('widgets', $title);

    $titles = new DocumentTitles;
    app()->instance(DocumentTitles::class, $titles);

    app(DocumentTitleComputedsRegistrar::class)->register();

    expect($titles->all())->toHaveKeys(['widgets', 'people', 'clinical_locations'])
        ->and($titles->all()['widgets'])->toBe($title);
});
