<?php

declare(strict_types=1);

use App\Services\ComputedFields\Reverse\PeopleReverseReferenceComputedValues;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Entries\EntryCollection;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Stache\Query\EntryQueryBuilder;
use Tests\TestCase;
use UAMSWeb\Aether\People\ComputedFields\Reverse\ReverseEntryReferenceResolver;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(PeopleReverseReferenceComputedValues::class);

/**
 * Pad Pest's mutant-child timeout once per process under ``--mutate``.
 */
beforeEach(function (): void {
    padMutateChildTimeout(12_000_000);
});

/*
|--------------------------------------------------------------------------
| PeopleReverseReferenceComputedValues (UAMS-Web/uams-statamic-archive#1374)
|--------------------------------------------------------------------------
|
| The `people` reverse-reference computed is thin wiring over the shared
| ReverseEntryReferenceResolver (whose real-Stache behavior — scalar/array/multi
| and nested-group storage matching — is proved in aether-people's ReverseEntryReferenceResolverTest).
| These mock the resolver to pin the exact call it makes: credited content
| deep-scans the nested credit groups (resolveNested) across the three content
| collections that author them. The last test runs the shared resolver itself, over
| entries that store a credit in each place.
|
| @covers \App\Services\ComputedFields\Reverse\PeopleReverseReferenceComputedValues
|
| @command php artisan test --compact tests/Feature/Services/ComputedFields/Reverse/PeopleReverseReferenceComputedValuesTest.php
*/

function peopleReverseEntry(?string $id): Entry
{
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('id')->andReturn($id);

    return $entry;
}

/**
 * A content entry storing only the given fields.
 *
 * @param  array<string, mixed>  $data
 */
function peopleReverseContentEntry(string $id, array $data): Entry
{
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('id')->andReturn($id);
    $entry->shouldReceive('get')->andReturnUsing(static fn (string $field): mixed => $data[$field] ?? null);
    $entry->shouldReceive('value')->with('editors_only')->andReturn(null);
    // The resolver checks the visibility level of `people` entries only
    $entry->shouldReceive('collectionHandle')->andReturn('posts');

    return $entry;
}

it('resolves credited content by deep-scanning the credit groups across the content collections', function (): void {
    $expected = EntryCollection::make();
    $entry = peopleReverseEntry('person-1');

    $resolver = Mockery::mock(ReverseEntryReferenceResolver::class);
    // Must use the NESTED matcher (the creator group's per-role sub-fields), not a
    // shallow resolve, and span all three creator-crediting collections.
    $resolver->shouldReceive('resolveNested')
        ->once()
        ->with(['posts', 'clinical_resources', 'knowledge_bases'], ['creator', 'segments', 'podcast_credits'], 'person-1')
        ->andReturn($expected);
    $resolver->shouldReceive('resolve')->never();

    expect((new PeopleReverseReferenceComputedValues($resolver))->resolveCreditedContent($entry))
        ->toBe($expected);
});

it('passes the entry id straight through, including a null id for an unsaved person', function (): void {
    // The resolver owns the id-less short-circuit; the service must forward whatever
    // id() returns without pre-filtering, so an unsaved person still delegates.
    $credited = EntryCollection::make();
    $entry = peopleReverseEntry(null);

    $resolver = Mockery::mock(ReverseEntryReferenceResolver::class);
    $resolver->shouldReceive('resolveNested')->once()->with(['posts', 'clinical_resources', 'knowledge_bases'], ['creator', 'segments', 'podcast_credits'], null)->andReturn($credited);

    $service = new PeopleReverseReferenceComputedValues($resolver);

    expect($service->resolveCreditedContent($entry))->toBe($credited);
});

it('finds a credit in each place content stores one, a podcast guest included (#170)', function (): void {
    $entries = EntryCollection::make([
        peopleReverseContentEntry('text-post', ['creator' => ['writer' => ['uhura']]]),
        peopleReverseContentEntry('video-post', ['segments' => [['type' => 'segment', 'creator' => ['host' => ['uhura']]]]]),
        peopleReverseContentEntry('episode-as-guest', ['podcast_credits' => ['host' => ['scott'], 'guest' => ['uhura']]]),
        peopleReverseContentEntry('episode-of-another', ['podcast_credits' => ['host' => ['scott'], 'guest' => []]]),
        peopleReverseContentEntry('uncredited', []),
    ]);

    CollectionFacade::shouldReceive('findByHandle')->andReturn(Mockery::mock(Collection::class));
    $query = Mockery::mock(EntryQueryBuilder::class);
    $query->shouldReceive('whereIn')->once()->with('collection', ['posts', 'clinical_resources', 'knowledge_bases'])->andReturnSelf();
    $query->shouldReceive('whereStatus')->once()->with('published')->andReturnSelf();
    $query->shouldReceive('get')->once()->andReturn($entries);
    EntryFacade::shouldReceive('query')->once()->andReturn($query);

    $credited = (new PeopleReverseReferenceComputedValues(new ReverseEntryReferenceResolver))
        ->resolveCreditedContent(peopleReverseEntry('uhura'));

    expect(array_map(static fn (mixed $entry): mixed => $entry instanceof Entry ? $entry->id() : null, $credited->values()->all()))
        ->toBe(['text-post', 'video-post', 'episode-as-guest']);
});
