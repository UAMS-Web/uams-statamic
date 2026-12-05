<?php

declare(strict_types=1);

use App\Providers\ComputedPropertiesProvider;
use App\Services\ComputedFields\Registration\AugmentedAssetComputedPipelinesRegistrar;
use App\Services\ComputedFields\Registration\ClinicalExpertiseCollectionComputedsRegistrar;
use App\Services\ComputedFields\Registration\ClinicalExpertiseStructureComputedsRegistrar;
use App\Services\ComputedFields\Registration\ClinicalLocationsInheritedParkingComputedsRegistrar;
use App\Services\ComputedFields\Registration\ClinicalLocationsStructureComputedsRegistrar;
use App\Services\ComputedFields\Registration\ClinicalResourcesProviderSpotlightComputedsRegistrar;
use App\Services\ComputedFields\Registration\ContentUsageComputedsRegistrar;
use App\Services\ComputedFields\Registration\DocumentTitleComputedsRegistrar;
use App\Services\ComputedFields\Registration\ImpliedOntologyCollectionComputedsRegistrar;
use App\Services\ComputedFields\Registration\IptcDigitalSourceCollectionComputedsRegistrar;
use App\Services\ComputedFields\Registration\LocationsInheritedAddressComputedsRegistrar;
use App\Services\ComputedFields\Registration\LocationsInheritedGalleryComputedsRegistrar;
use App\Services\ComputedFields\Registration\PeopleOnlyCollectionComputedsRegistrar;
use App\Services\ComputedFields\Registration\PeopleReverseReferenceComputedsRegistrar;
use App\Services\ComputedFields\Registration\PostsReadingMetricsCollectionComputedsRegistrar;
use App\Services\ComputedFields\Registration\QuantitativeValueDurationComputedsRegistrar;
use App\Services\ComputedFields\Registration\RoleTitleMirroredComputedsRegistrar;
use App\Services\ComputedFields\Registration\SitemapInclusionComputedsRegistrar;
use App\Services\ComputedFields\Registration\SpecialInterestInverseComputedsRegistrar;
use App\Services\ComputedFields\Registration\SubsiteContentPageHubComputedsRegistrar;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Tests\TestCase;
use UAMSWeb\Aether\People\Listeners\StripProviderPeopleVirtualFieldsOnEntrySaving;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * Registration edge cases for computed-field registrars and the virtual-field
 * stripping listener.
 *
 * @covers \App\Services\ComputedFields\Registration\RoleTitleMirroredComputedsRegistrar
 * @covers \App\Services\ComputedFields\Registration\QuantitativeValueDurationComputedsRegistrar
 *
 * The two registrar cases here only check that registering does not throw. They
 * reach none of the computed callbacks, so they make no mutation claim for those
 * classes: RoleTitleMirroredComputedsRegistrar and
 * QuantitativeValueDurationComputedsRegistrar are covered by their own tests under
 * tests/Feature/Services/ComputedFields/Registration/.
 *
 * Mutation-clean on UAMSWeb\Aether\People\Listeners\StripProviderPeopleVirtualFieldsOnEntrySaving
 * (UAMS-Web/uams-statamic#315), with one accepted equivalent annotated in the
 * listener: the strict flag on the collection-handle `in_array()`, since a string
 * or null handle matches the non-numeric collection handles loosely or strictly alike.
 *
 * The last test pins ComputedPropertiesProvider::boot() calling every registrar's register(),
 * the survivors the #1411 record measured on it (#870).
 *
 * @command  php artisan test --compact tests/Feature/Providers/ComputedPropertiesProviderRegistrationTest.php
 */
it('registers role title computed value fields without error when the derivations list is empty', function (): void {
    // Registering from the empty configuration list is the whole contract, so
    // "nothing was thrown" is the assertion. throwableFrom() rather than
    // `->not->toThrow(…)`: that idiom passes on any throwable outside the class it
    // names, and covering the tree with two of them would register twice (UAMS-Web/uams-statamic-archive#1759).
    expect(throwableFrom(fn () => (new RoleTitleMirroredComputedsRegistrar)->register()))->toBeNull();
});

it('registers quantitative value duration total years without error when the field list is empty', function (): void {
    // Registering from the empty configuration list is the whole contract, so
    // "nothing was thrown" is the assertion.
    expect(throwableFrom(fn () => (new QuantitativeValueDurationComputedsRegistrar)->register()))->toBeNull();
});

it('strips virtual activity computeds from people certification sets on entry saving', function (): void {
    // Mock a people collection entry carrying virtual certification computeds
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('collectionHandle')
        ->andReturn('people');
    $entry->shouldReceive('get')
        ->andReturnUsing(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'research_publication_select' => [],
                'certifications' => [
                    [
                        'board' => 'x',
                        'activity_valid_for' => 'v',
                        'activity_active_query' => 'v2',
                    ],
                ],
                default => $default,
            }
        );
    $entry->shouldReceive('set')
        ->once()
        ->with(
            'certifications',
            [
                [
                    'board' => 'x',
                ],
            ]
        );

    // Dispatch the entry saving listener to strip virtual certification fields
    $listener = new StripProviderPeopleVirtualFieldsOnEntrySaving;
    $listener->handle(new EntrySaving($entry));
});

it('leaves an entry outside the provider and people collections untouched', function (): void {
    // An unsupported entry is never read or written, so a publication set it
    // carries keeps its PubMed field.
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('collectionHandle')->andReturn('posts');
    $entry->shouldNotReceive('get');
    $entry->shouldNotReceive('set');

    (new StripProviderPeopleVirtualFieldsOnEntrySaving)->handle(new EntrySaving($entry));
});

it('strips certification computeds when the sets arrive as a collection', function (): void {
    // A replicator value can be an Illuminate collection; it is unwrapped to an
    // array before the virtual fields are removed.
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('collectionHandle')->andReturn('people');
    $entry->shouldReceive('get')
        ->andReturnUsing(fn (string $key, mixed $default = null): mixed => match ($key) {
            'research_publication_select' => [],
            'certifications' => collect([
                ['board' => 'x', 'activity_valid_for' => 'v', 'activity_active_query' => 'v2'],
            ]),
            default => $default,
        });
    $entry->shouldReceive('set')->once()->with('certifications', [['board' => 'x']]);

    (new StripProviderPeopleVirtualFieldsOnEntrySaving)->handle(new EntrySaving($entry));
});

it('writes nothing back for a people entry with no certifications', function (): void {
    // An empty certification list is left as it is rather than rewritten.
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('collectionHandle')->andReturn('people');
    $entry->shouldReceive('get')
        ->andReturnUsing(fn (string $key, mixed $default = null): mixed => $key === 'certifications' ? [] : $default);
    $entry->shouldNotReceive('set');

    (new StripProviderPeopleVirtualFieldsOnEntrySaving)->handle(new EntrySaving($entry));
});

it('registers every computed-field registrar, in order, when the provider boots (#870)', function (): void {
    $registrars = [
        AugmentedAssetComputedPipelinesRegistrar::class,
        ClinicalExpertiseCollectionComputedsRegistrar::class,
        SubsiteContentPageHubComputedsRegistrar::class,
        ImpliedOntologyCollectionComputedsRegistrar::class,
        SpecialInterestInverseComputedsRegistrar::class,
        PostsReadingMetricsCollectionComputedsRegistrar::class,
        RoleTitleMirroredComputedsRegistrar::class,
        QuantitativeValueDurationComputedsRegistrar::class,
        IptcDigitalSourceCollectionComputedsRegistrar::class,
        PeopleOnlyCollectionComputedsRegistrar::class,
        SitemapInclusionComputedsRegistrar::class,
        ClinicalLocationsInheritedParkingComputedsRegistrar::class,
        LocationsInheritedAddressComputedsRegistrar::class,
        LocationsInheritedGalleryComputedsRegistrar::class,
        ClinicalLocationsStructureComputedsRegistrar::class,
        ClinicalExpertiseStructureComputedsRegistrar::class,
        PeopleReverseReferenceComputedsRegistrar::class,
        ContentUsageComputedsRegistrar::class,
        DocumentTitleComputedsRegistrar::class,
        ClinicalResourcesProviderSpotlightComputedsRegistrar::class,
    ];

    // The registrars are final, so each is bound to a stand-in that records its register() call
    $calls = new ArrayObject;

    foreach ($registrars as $registrar) {
        app()->instance($registrar, new readonly class($registrar, $calls)
        {
            /**
             * @param  ArrayObject<int, string>  $calls
             */
            public function __construct(private string $registrar, private ArrayObject $calls) {}

            public function register(): void
            {
                $this->calls->append($this->registrar);
            }
        });
    }

    new ComputedPropertiesProvider(app())->boot();

    expect($calls->getArrayCopy())->toBe($registrars);
});
