<?php

declare(strict_types=1);

use App\Services\ComputedFields\Registration\DocumentTitleComputedsRegistrar;
use App\Services\Seo\DocumentTitle;
use App\Support\Collections\CollectionExtensions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\TestCase;
use UAMSWeb\Aether\Seo\Titles\DocumentTitles;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(DocumentTitleComputedsRegistrar::class);

/**
 * Pad Pest's mutant-child timeout once per process under ``--mutate``.
 */
beforeEach(function (): void {
    padMutateChildTimeout();
});

/**
 * @covers \App\Services\ComputedFields\Registration\DocumentTitleComputedsRegistrar
 *
 * @command php artisan test --compact tests/Feature/Services/ComputedFields/Registration/DocumentTitleComputedsRegistrarTest.php
 */
it('registers every extension document title, then the clinical location title, on the add-on registry', function (): void {
    $kirk = fn (): string => 'Kirk';
    $spock = fn (): string => 'Spock';

    $extensions = new CollectionExtensions;
    $extensions->documentTitle('knowledge_bases', $kirk);
    $extensions->documentTitle('people', $spock);

    $title = app(DocumentTitle::class);
    $titles = new DocumentTitles;

    (new DocumentTitleComputedsRegistrar($title, $extensions, $titles))->register();

    $registered = $titles->all();

    expect(array_keys($registered))->toBe(['knowledge_bases', 'people', 'clinical_locations'])
        ->and($registered['knowledge_bases'])->toBe($kirk)
        ->and($registered['people'])->toBe($spock);

    // The location title is the service's own method, bound to the injected instance.
    $location = new ReflectionFunction($registered['clinical_locations']);

    expect($location->getName())->toBe('forClinicalLocation')
        ->and($location->getClosureThis())->toBe($title);
});

it('gives the booted site the provider and location titles through the add-on registry', function (): void {
    expect(app(DocumentTitles::class)->all())->toHaveKeys(['people', 'clinical_locations']);
});
