<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Blink;
use Statamic\Facades\Entry;
use Tests\Support\EntriesAndTermsIsolatedTestCase;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\MedicalOrganizationSubtypeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaClassificationsIdentifiersMerger;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

uses(EntriesAndTermsIsolatedTestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaOutputService::class);

beforeEach(function (): void {
    Blink::flush();
    ensureAudioSeriesTaxonomyRegistered();
});

/**
 * Pins the early nulls of {@see SchemaOutputService::resolvePodcastEpisodeAtType()}:
 * no entry or no declared types, and a podcast entry for which the co-typing
 * resolver adds nothing. The podcast entry's `series` points at the real
 * `uams-health-talk` audio series term (subtype `podcast`) on the isolated
 * entries and terms Stache; the resolver is a mock handed to the constructor.
 *
 * @command  php artisan test --compact tests/Feature/Services/SchemaTemplates/SchemaOutputServicePodcastAtTypeTest.php
 */

/**
 * The service built with the given podcast co-typing resolver.
 */
function sosPodcastService(PodcastEpisodeAtTypeResolver $resolver): SchemaOutputService
{
    return new SchemaOutputService(
        app(SchemaTemplatesCascadeService::class),
        app(SchemaClassificationsIdentifiersMerger::class),
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        app(MedicalOrganizationSubtypeAtTypeResolver::class),
        $resolver
    );
}

/**
 * An in-memory posts entry whose `series` is the given audio series slug.
 */
function sosPodcastEntry(string $series): StatamicEntry
{
    $entry = Entry::make();

    if (! $entry instanceof StatamicEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry');
    }

    $entry->collection('posts');
    $entry->blueprint('audio');
    $entry->locale('health');
    $entry->id('e-podcast');
    $entry->slug('e-podcast');
    $entry->data(['series' => $series]);

    return $entry;
}

/**
 * A co-typing resolver mock that answers the given @type list.
 *
 * @param  array<int, string>  $answer  What `resolve()` returns.
 */
function sosPodcastResolver(array $answer): PodcastEpisodeAtTypeResolver&MockInterface
{
    /** @var PodcastEpisodeAtTypeResolver&MockInterface $resolver */
    $resolver = Mockery::mock(PodcastEpisodeAtTypeResolver::class);
    $resolver->shouldReceive('resolve')->andReturn($answer);

    return $resolver;
}

it('gives the resolver\'s @type for a podcast entry', function (): void {
    expect(sosPodcastService(sosPodcastResolver(['Article', 'PodcastEpisode']))->resolvePodcastEpisodeAtType(sosPodcastEntry('uams-health-talk'), ['Article']))
        ->toBe(['Article', 'PodcastEpisode']);
});
