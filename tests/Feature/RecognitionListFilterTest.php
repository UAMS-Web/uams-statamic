<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Assert;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;
use Statamic\Query\Builder;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Stache\Stores\Store;
use Tests\Support\ContentSubmodule;
use Tests\Support\EntriesAndTermsIsolatedTestCase;
use UAMSWeb\Aether\People\Scopes\RecognitionListMembership;

uses(EntriesAndTermsIsolatedTestCase::class);

/**
 * The Find-a-Doc provider-block recognition-list filter (UAMS-Web/uams-statamic-archive#1176): the block control
 * and the `recognition_list_membership` scope that narrows the provider listing to
 * a chosen recognition list (or category), riding on the UAMS-Web/uams-statamic-archive#1546 top-level
 * `recognition_lists` relationship.
 *
 * The scope's list→descendant expansion queries the recognition_lists structure, so
 * those cases run against the migrated lists and skip when they are absent. The person
 * filed under one is saved here: the import fills the lists of the stored people, so a
 * stored person can lose or gain one at any time.
 *
 * @command  php artisan test --compact tests/Feature/RecognitionListFilterTest.php
 */

/**
 * Apply the recognition-list scope and return the builder apply() hands back, so
 * the caller can assert the scope's documented pass-through — apply() returns the
 * builder so it composes in the block scope pipe list.
 *
 * @param  array<string, mixed>  $values
 */
function applyRecognitionListScope(RecognitionListMembership $scope, EntryQueryBuilder $query, array $values): Builder
{
    return $scope->apply($query, $values);
}

/** The migrated recognition_lists collection, or skip. */
function recFilterSkipWithoutContent(): void
{
    /** @var Store $collectionsStore */
    $collectionsStore = Stache::store('collections');
    /** @var string $collectionsDirectory */
    $collectionsDirectory = $collectionsStore->directory();

    if (! File::exists($collectionsDirectory.'recognition_lists.yaml')) {
        ContentSubmodule::reportMissing('migrated recognition_lists collection');
    }
}

/** File a person under one category of a list, not under the list itself. */
function recFilterSaveMember(): void
{
    /** @var EntryQueryBuilder $query */
    $query = Entry::query();
    $query->where('collection', 'recognition_lists');
    $query->where('slug', 'best-doctors-in-america-2020-orthopaedic-surgery');
    /** @var Statamic\Entries\Entry|null $category */
    $category = $query->first();
    expect($category)->not->toBeNull();

    /** @var Statamic\Entries\Entry $person */
    $person = Entry::make();
    $person->collection('people');
    $person->locale('default');
    $person->slug('leonard-mccoy');
    $person->data(['title' => 'Leonard McCoy', 'recognition_lists' => [$category?->id()]]);
    $person->saveQuietly();
}

/**
 * Apply the scope to a people query and return the matched slugs.
 *
 * @return Collection<int, string>
 */
function recFilterMatchedSlugs(string $recognitionParam): Collection
{
    /** @var EntryQueryBuilder $query */
    $query = Entry::query();
    $query->where('collection', 'people');
    applyRecognitionListScope(new RecognitionListMembership, $query, ['recognition_lists' => $recognitionParam]);

    /** @var Collection<int, Statamic\Entries\Entry> $people */
    $people = $query->get();

    return $people->map(function (Statamic\Entries\Entry $entry): string {
        /** @var string $slug */
        $slug = $entry->slug();

        return $slug;
    });
}

it('wires the recognition_list_membership scope into the provider block query', function () {
    $partial = File::get(servedResourcePath('views/page_builder/_uamsweb_block_fad_providers.antlers.html'));

    // The block composes the recognition filter with the block's choice filters (picked
    // providers, locations, regions and expertise) as a pipe-listed second scope, passing
    // the block's selected ids.
    expect($partial)->toContain('fad_block_choices|recognition_list_membership');
    expect($partial)->toContain("recognition_lists=\"{{ recognition_lists | pluck:'id' | implode:',' }}\"");
});

it('narrows to a category member when filtering by that category', function () {
    recFilterSkipWithoutContent();
    recFilterSaveMember();

    /** @var EntryQueryBuilder $categoryQuery */
    $categoryQuery = Entry::query();
    $categoryQuery->where('collection', 'recognition_lists');
    $categoryQuery->where('slug', 'best-doctors-in-america-2020-orthopaedic-surgery');
    /** @var Statamic\Entries\Entry|null $category */
    $category = $categoryQuery->first();
    /** @var string|null $categoryId */
    $categoryId = $category?->id();

    // A null id would degrade to the scope's blank→pass-through, so the positive
    // assertion below would trivially pass on a dropped fixture — guard it loud.
    expect($categoryId)->not->toBeNull();
    expect(recFilterMatchedSlugs((string) $categoryId))->toContain('leonard-mccoy');
});

it('expands a selected list to also match members filed under its categories', function () {
    recFilterSkipWithoutContent();
    recFilterSaveMember();

    // The person is filed under the "Orthopaedic Surgery" category of this list,
    // NOT the list node directly — so matching by the LIST must expand to descendants.
    /** @var EntryQueryBuilder $listQuery */
    $listQuery = Entry::query();
    $listQuery->where('collection', 'recognition_lists');
    $listQuery->where('slug', 'best-doctors-in-america-2020');
    /** @var Statamic\Entries\Entry|null $list */
    $list = $listQuery->first();
    /** @var string|null $listId */
    $listId = $list?->id();

    expect($listId)->not->toBeNull();
    expect(recFilterMatchedSlugs((string) $listId))->toContain('leonard-mccoy');
});

it('returns the same query builder so it composes in the block scope pipe list', function () {
    recFilterSkipWithoutContent();

    /** @var EntryQueryBuilder $listQuery */
    $listQuery = Entry::query();
    $listQuery->where('collection', 'recognition_lists');
    $listQuery->where('slug', 'best-doctors-in-america-2020');
    /** @var Statamic\Entries\Entry|null $list */
    $list = $listQuery->first();
    /** @var string|null $listId */
    $listId = $list?->id();
    expect($listId)->not->toBeNull();

    /** @var EntryQueryBuilder $query */
    $query = Entry::query();
    $query->where('collection', 'people');
    $result = applyRecognitionListScope(new RecognitionListMembership, $query, ['recognition_lists' => (string) $listId]);

    expect($result)->toBe($query);
});

it('excludes a provider not on the filtered recognition list', function () {
    recFilterSkipWithoutContent();
    recFilterSaveMember();

    // The person is on a list, and not on this one
    /** @var EntryQueryBuilder $otherListQuery */
    $otherListQuery = Entry::query();
    $otherListQuery->where('collection', 'recognition_lists');
    $otherListQuery->where('slug', 'soiree-top-docs-2021');
    /** @var Statamic\Entries\Entry|null $otherList */
    $otherList = $otherListQuery->first();
    /** @var string|null $otherListId */
    $otherListId = $otherList?->id();

    expect($otherListId)->not->toBeNull();
    expect(recFilterMatchedSlugs((string) $otherListId))->not->toContain('leonard-mccoy');
});
