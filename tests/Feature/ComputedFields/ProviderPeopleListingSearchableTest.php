<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry;
use Statamic\Entries\EntryCollection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Fields\Blueprint;
use Statamic\Stache\Repositories\EntryRepository as StacheEntryRepository;
use Tests\TestCase;
use UAMSWeb\Aether\Campus\Services\FacilityInheritedAddressService;
use UAMSWeb\Aether\Clinical\Computeds\ProviderPeople\ProviderLayerListingComputedValues;
use UAMSWeb\Aether\Clinical\Locations\LocationInheritedAddressService;
use UAMSWeb\Aether\Clinical\Support\ClinicalProviderProfileEligibility;
use UAMSWeb\Aether\People\ComputedFields\ProviderPeople\ProviderPeopleListingComputedValues;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * Regression tests for the people/providers `searchable` computed and its
 * separation inputs.
 *
 * Guards the UAMS-Web/uams-statamic-archive#802 `separated` -> `clinical_separated_query` handle rename (the
 * computed reads were initially missed) and the `searchable` dependency on
 * `hidden_from_provider_list_query`.
 *
 * The location-derived provider computeds (regions, portal, brand organizations, the
 * directory filter text and profile eligibility) moved to `aether-clinical`'s
 * `ProviderLayerListingComputedValues` with `aether-people` v0.9.0 (UAMS-Web/uams-statamic#1612),
 * so those cases build that class; the separation and `searchable` cases keep the people one.
 */

/**
 * Build a mocked entry whose get() resolves from $data honoring defaults.
 *
 * @param  array<mixed>  $data  Field handle => stored value
 */
function providerPeopleListingSearchableMockEntry(array $data, string $status = 'published'): Entry
{
    $entry = Mockery::mock(Entry::class);

    $entry->shouldReceive('get')->andReturnUsing(
        fn (string $key, $default = null) => $data[$key] ?? $default
    );

    $entry->shouldReceive('status')->andReturn($status);

    return $entry;
}

function providerPeopleListingSearchableService(): ProviderPeopleListingComputedValues
{
    return app(ProviderPeopleListingComputedValues::class);
}

it('is searchable when neither separated nor hidden', function (): void {
    expect(
        providerPeopleListingSearchableService()->computeSearchable(
            providerPeopleListingSearchableMockEntry([])
        )
    )->toBeTrue();
});

it('is not searchable when hidden from provider list', function (): void {
    $entry = providerPeopleListingSearchableMockEntry([
        'hidden_from_provider_list_query' => true,
    ]);

    expect(providerPeopleListingSearchableService()->computeSearchable($entry))->toBeFalse();
});

it('is not searchable during active separation window', function (): void {
    $entry = providerPeopleListingSearchableMockEntry([
        'clinical_separated_query' => true,
        'separated_start_date' => Carbon::yesterday()->toDateString(),
        'separated_end_date' => Carbon::tomorrow()->toDateString(),
    ]);

    expect(providerPeopleListingSearchableService()->isSeparatedActive($entry))->toBeTrue();
    expect(providerPeopleListingSearchableService()->computeSearchable($entry))->toBeFalse();
});

it('ignores the legacy separated handle in computeds', function (): void {
    // The pre-rename `separated` key must be ignored after the UAMS-Web/uams-statamic-archive#802 rename.
    $entry = providerPeopleListingSearchableMockEntry([
        'separated' => true,
        'separated_start_date' => Carbon::yesterday()->toDateString(),
        'separated_end_date' => Carbon::tomorrow()->toDateString(),
    ]);

    expect(providerPeopleListingSearchableService()->isSeparatedActive($entry))->toBeFalse();
    expect(providerPeopleListingSearchableService()->computeSearchable($entry))->toBeTrue();
});

it('reads the renamed handle in the separated unpublish query', function (): void {
    $entry = providerPeopleListingSearchableMockEntry([
        'clinical_separated_query' => true,
        'separated_end_date' => Carbon::yesterday()->toDateString(),
    ]);

    expect(
        providerPeopleListingSearchableService()->computeSeparatedUnpublishQuery($entry)
    )->toBeTrue();
});

/**
 * A service over a mocked entry repository, with the real location address resolver.
 *
 * A related double is a top-level location (no parent, not contained), so the resolver
 * answers with its own stored regions; how a child inherits its parent's region is
 * `LocationInheritedAddressServiceTest`'s.
 */
function providerPeopleListingServiceOver(StacheEntryRepository $repository): ProviderLayerListingComputedValues
{
    return new ProviderLayerListingComputedValues(
        new ClinicalProviderProfileEligibility,
        $repository,
        new LocationInheritedAddressService(new FacilityInheritedAddressService)
    );
}

/**
 * A related-entry double in the given collection with the given field values.
 *
 * @param  array<string, mixed>  $data
 * @param  string|null  $id  The linked id the double stands for, where the service reads it back by id
 */
function providerPeopleRelated(string $collection, array $data, ?string $id = null): Entry
{
    $blueprint = Mockery::mock(Blueprint::class);
    $blueprint->shouldReceive('handle')->andReturn('location');

    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('collectionHandle')->andReturn($collection);
    $entry->shouldReceive('id')->andReturn($id ?? spl_object_hash($entry));
    $entry->shouldReceive('blueprint')->andReturn($blueprint);
    $entry->shouldReceive('parent')->andReturnNull();
    $entry->shouldReceive('get')->andReturnUsing(fn (string $key, $default = null) => $data[$key] ?? $default);
    $entry->shouldReceive('offsetGet')->andReturnUsing(fn (string $key) => $data[$key] ?? null);
    $entry->shouldReceive('offsetExists')->andReturnUsing(fn (string $key) => array_key_exists($key, $data));
    $entry->shouldReceive('__get')->andReturnUsing(fn (string $key) => $data[$key] ?? null);
    $entry->shouldReceive('__isset')->andReturnUsing(fn (string $key) => array_key_exists($key, $data));

    return $entry;
}

it('reads nothing from locations when the entry links none', function (string $method, mixed $empty) {
    $repository = Mockery::mock(StacheEntryRepository::class);
    $repository->shouldReceive('whereInId')->never();
    $repository->shouldReceive('find')->never();

    expect(providerPeopleListingServiceOver($repository)->{$method}(providerPeopleListingSearchableMockEntry([])))->toBe($empty);
})->with([
    'brand organizations' => ['computeBrandOrganizations', []],
    'regions' => ['computeRegions', []],
    'portal' => ['computePortal', null],
]);

it('collects distinct non-empty values from the linked locations, skipping non-entries', function (string $method, string $field) {
    $repository = Mockery::mock(StacheEntryRepository::class);
    $repository->shouldReceive('whereInId')->once()->with(['l1', 'l2', 'l3', 'l4', 'l5'])->andReturn(EntryCollection::make([
        providerPeopleRelated('clinical_locations', [$field => 'A'], 'l1'),
        'not an entry',
        providerPeopleRelated('clinical_locations', [$field => 'A'], 'l3'),
        providerPeopleRelated('clinical_locations', [], 'l4'),
        providerPeopleRelated('clinical_locations', [$field => 'B'], 'l5'),
    ]));

    expect(providerPeopleListingServiceOver($repository)->{$method}(providerPeopleListingSearchableMockEntry(['clinical_locations' => ['l1', 'l2', 'l3', 'l4', 'l5']])))
        ->toBe(['A', 'B']);
})->with([
    'brand organizations' => ['computeBrandOrganizations', 'brand_organization'],
    'regions' => ['computeRegions', 'regions'],
]);

it('takes a contained location region from its facility, not from the stored field', function () {
    // The resolver, not the stored field, decides a location's region (UAMS-Web/uams-statamic-archive#2608): a location
    // inside a facility takes the facility's, whatever it stored itself.
    $facility = providerPeopleRelated('points_of_interest', ['regions' => 'central-arkansas']);
    EntryFacade::shouldReceive('find')->with('fac')->andReturn($facility);

    $repository = Mockery::mock(StacheEntryRepository::class);
    $repository->shouldReceive('whereInId')->once()->with(['contained'])->andReturn(EntryCollection::make([
        providerPeopleRelated('clinical_locations', ['facility_query' => true, 'facility' => ['fac'], 'regions' => 'STORED-REGION'], 'contained'),
    ]));

    expect(providerPeopleListingServiceOver($repository)->computeRegions(providerPeopleListingSearchableMockEntry(['clinical_locations' => ['contained']])))
        ->toBe(['central-arkansas']);
});

it('reads the portal from the first linked location only', function () {
    $repository = Mockery::mock(StacheEntryRepository::class);
    $repository->shouldReceive('find')->once()->with('first')->andReturn(providerPeopleRelated('clinical_locations', ['portals' => 'mychart']));

    expect(providerPeopleListingServiceOver($repository)->computePortal(providerPeopleListingSearchableMockEntry(['clinical_locations' => ['first', 'second']])))
        ->toBe('mychart');
});

it('reads no portal when the first linked location does not resolve', function () {
    $repository = Mockery::mock(StacheEntryRepository::class);
    $repository->shouldReceive('find')->once()->with('gone')->andReturnNull();

    expect(providerPeopleListingServiceOver($repository)->computePortal(providerPeopleListingSearchableMockEntry(['clinical_locations' => ['gone']])))->toBeNull();
});

it('joins the distinct titles of each relation from its own collection only', function () {
    $repository = Mockery::mock(StacheEntryRepository::class);
    $repository->shouldReceive('whereInId')->with(['e1', 'e2', 'e3'])->andReturn(EntryCollection::make([
        'not an entry',
        providerPeopleRelated('clinical_expertise', ['title' => 'Cardiology']),
        providerPeopleRelated('clinical_conditions', ['title' => 'Wrong collection']),
        providerPeopleRelated('clinical_expertise', ['title' => '']),
    ]));
    $repository->shouldReceive('whereInId')->with(['c1', 'c2'])->andReturn(EntryCollection::make([
        providerPeopleRelated('clinical_conditions', ['title' => 'Arrhythmia']),
        'not an entry',
    ]));
    $repository->shouldReceive('whereInId')->with(['t1', 't2'])->andReturn(EntryCollection::make([
        'not an entry',
        providerPeopleRelated('clinical_services', ['title' => 'Ablation']),
        providerPeopleRelated('clinical_services', ['title' => 'Cardiology']),
    ]));

    $entry = providerPeopleListingSearchableMockEntry(['expertise' => ['e1', 'e2', 'e3'], 'conditions' => ['c1', 'c2'], 'treatments' => ['t1', 't2']]);

    expect(providerPeopleListingServiceOver($repository)->computeAspFilter($entry))->toBe('Cardiology; Arrhythmia; Ablation');
});

it('builds an empty filter when the entry has no relations', function () {
    $repository = Mockery::mock(StacheEntryRepository::class);
    $repository->shouldReceive('whereInId')->never();

    expect(providerPeopleListingServiceOver($repository)->computeAspFilter(providerPeopleListingSearchableMockEntry([])))->toBe('');
});

it('builds the filter from whichever relations are present', function (string $field, string $collection) {
    $repository = Mockery::mock(StacheEntryRepository::class);
    $repository->shouldReceive('whereInId')->once()->with(['x'])->andReturn(EntryCollection::make([
        providerPeopleRelated($collection, ['title' => 'Only']),
    ]));

    expect(providerPeopleListingServiceOver($repository)->computeAspFilter(providerPeopleListingSearchableMockEntry([$field => ['x']])))->toBe('Only');
})->with([
    'expertise' => ['expertise', 'clinical_expertise'],
    'conditions' => ['conditions', 'clinical_conditions'],
    'treatments' => ['treatments', 'clinical_services'],
]);

it('flags a separation for unpublishing only once its end date has passed', function (mixed $separated, ?string $end, bool $expected) {
    Carbon::setTestNow('2026-10-08 12:00:00');

    try {
        $data = ['separated_end_date' => $end];
        if ($separated !== 'omit') {
            $data['clinical_separated_query'] = $separated;
        }
        $entry = providerPeopleListingSearchableMockEntry($data);

        expect(providerPeopleListingSearchableService()->computeSeparatedUnpublishQuery($entry))->toBe($expected);
    } finally {
        Carbon::setTestNow();
    }
})->with([
    'ended yesterday' => [true, '2026-10-07', true],
    'ends today' => [true, '2026-10-08', false],
    'ends tomorrow' => [true, '2026-10-09', false],
    'not separated' => [false, '2026-10-07', false],
    'no separated flag' => ['omit', '2026-10-07', false],
    'no end date' => [true, null, false],
]);

it('reads a separation as active only for a published entry within its dates', function (array $data, string $status, bool $expected) {
    Carbon::setTestNow('2026-10-08 12:00:00');

    try {
        $entry = providerPeopleListingSearchableMockEntry($data, $status);

        expect(providerPeopleListingSearchableService()->isSeparatedActive($entry))->toBe($expected)
            ->and(providerPeopleListingSearchableService()->computeSearchable($entry))->toBe(! $expected);
    } finally {
        Carbon::setTestNow();
    }
})->with([
    'within' => [['clinical_separated_query' => true, 'separated_start_date' => '2026-10-01', 'separated_end_date' => '2026-10-31'], 'published', true],
    'starts today' => [['clinical_separated_query' => true, 'separated_start_date' => '2026-10-08', 'separated_end_date' => '2026-10-31'], 'published', true],
    'ends today' => [['clinical_separated_query' => true, 'separated_start_date' => '2026-10-01', 'separated_end_date' => '2026-10-08'], 'published', true],
    'starts tomorrow' => [['clinical_separated_query' => true, 'separated_start_date' => '2026-10-09', 'separated_end_date' => '2026-10-31'], 'published', false],
    'ended yesterday' => [['clinical_separated_query' => true, 'separated_start_date' => '2026-10-01', 'separated_end_date' => '2026-10-07'], 'published', false],
    'draft' => [['clinical_separated_query' => true, 'separated_start_date' => '2026-10-01', 'separated_end_date' => '2026-10-31'], 'draft', false],
    'not separated' => [['separated_start_date' => '2026-10-01', 'separated_end_date' => '2026-10-31'], 'published', false],
    'no start date' => [['clinical_separated_query' => true, 'separated_end_date' => '2026-10-31'], 'published', false],
    'no end date' => [['clinical_separated_query' => true, 'separated_start_date' => '2026-10-01'], 'published', false],
]);

it('delegates clinical profile eligibility to the configured rules', function () {
    config(['clinical_provider_profile' => ['base' => [], 'paths' => [[['field' => 'x', 'operator' => 'not_empty']]]]]);

    $service = app(ProviderLayerListingComputedValues::class);

    expect($service->computeClinicalProviderProfileEligibleQuery(providerPeopleListingSearchableMockEntry(['x' => 'y'])))->toBeTrue()
        ->and($service->computeClinicalProviderProfileEligibleQuery(providerPeopleListingSearchableMockEntry([])))->toBeFalse();
});
