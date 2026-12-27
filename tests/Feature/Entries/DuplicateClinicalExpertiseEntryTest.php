<?php

declare(strict_types=1);

use App\Listeners\ValidateClinicalExpertiseEntry;
use Illuminate\Support\Collection as IlluminateCollection;
use Statamic\Actions\DuplicateEntry;
use Statamic\Auth\File\User as FileUser;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\CollectionTree;
use Statamic\Structures\Page;
use Tests\Support\ContentSubmodule;
use Tests\Support\EntriesTermsAndTreesIsolatedTestCase;

use function Pest\Laravel\actingAs;

uses(EntriesTermsAndTreesIsolatedTestCase::class);

covers(ValidateClinicalExpertiseEntry::class);

/**
 * The Control Panel's Duplicate action on the `clinical_expertise` collection (#2505).
 *
 * The action saves the copy before it places it in the tree, and
 * {@see ValidateClinicalExpertiseEntry} refuses a content page without a parent, so
 * the action itself is run here, with its events, on entries placed in a real tree.
 * The parent lookup alone is covered in ValidateClinicalExpertiseEntryTest.
 *
 * @command  php artisan test --compact tests/Feature/Entries/DuplicateClinicalExpertiseEntryTest.php
 */

/** Slug prefix of every entry this file makes, copies included. */
const DUPLICATE_EXPERTISE_SLUG_PREFIX = 'zz-duplicate-expertise-test-';

/**
 * The entries this file made, read from the repository.
 *
 * @return list<Entry>
 */
function duplicateExpertiseEntries(): array
{
    $query = mustBe(EntryQueryBuilder::class, EntryFacade::query(), 'the entry query');
    $query->where('collection', 'clinical_expertise');

    /** @var IlluminateCollection<int, Entry> $entries */
    $entries = $query->get();

    return array_values($entries->filter(function (Entry $entry): bool {
        $slug = $entry->slug();

        return is_string($slug) && str_starts_with($slug, DUPLICATE_EXPERTISE_SLUG_PREFIX);
    })->all());
}

/**
 * Remove every entry this file made, through the repository, so no event fires and the
 * tree validator does not see a content page that has lost its place.
 */
function tearDownDuplicateExpertiseEntries(): void
{
    foreach (duplicateExpertiseEntries() as $entry) {
        EntryFacade::delete($entry);
    }
}

/**
 * Save a published entry on `health` without events.
 *
 * @param  array<string, mixed>  $data
 */
function makeDuplicateExpertiseEntry(string $blueprint, array $data): Entry
{
    $entry = mustBe(Entry::class, EntryFacade::make(), 'a new entry');
    $entry->collection('clinical_expertise');
    $entry->locale('health');
    $entry->blueprint($blueprint);
    $entry->slug(DUPLICATE_EXPERTISE_SLUG_PREFIX.$blueprint);
    $entry->data($data);
    $entry->saveQuietly();

    return $entry;
}

/** The `health` tree of the collection. */
function duplicateExpertiseTree(): CollectionTree
{
    $collection = mustBe(Collection::class, CollectionFacade::findByHandle('clinical_expertise'), 'the clinical_expertise collection');
    $structure = mustBe(CollectionStructure::class, $collection->structure(), 'the clinical_expertise structure');

    return mustBe(CollectionTree::class, $structure->in('health'), 'the health tree');
}

/** The id of the entry another one sits under in the tree, or null at the top level. */
function duplicateExpertiseParentId(Entry $entry): ?string
{
    $page = mustBe(Page::class, duplicateExpertiseTree()->find($entry->id()), 'the page of the entry');
    $parent = $page->parent();

    return $parent === null ? null : mustBeString(mustBe(Page::class, $parent, 'the parent page')->id(), 'the parent id');
}

/** Run the Duplicate action on an entry and return the copy. */
function duplicateExpertiseEntry(Entry $original): Entry
{
    (new DuplicateEntry)->run(collect([$original]), []);

    $copies = array_values(array_filter(
        duplicateExpertiseEntries(),
        fn (Entry $entry): bool => $entry->get('duplicated_from') === $original->id(),
    ));

    expect($copies)->toHaveCount(1);

    return $copies[0];
}

beforeEach(function (): void {
    if (! CollectionFacade::findByHandle('clinical_expertise')) {
        ContentSubmodule::reportMissing('the clinical_expertise collection config');
    }

    tearDownDuplicateExpertiseEntries();

    $user = mustBe(FileUser::class, User::make(), 'the acting user');
    $user->id('duplicate-expertise-user');
    $user->email('uhura@example.test');
    $user->makeSuper();
    actingAs($user);
});

afterEach(fn () => tearDownDuplicateExpertiseEntries());

it('duplicates a content page beside the original, under the same Area of Expertise', function (string $blueprint): void {
    $area = makeDuplicateExpertiseEntry('clinical_expertise', ['title' => 'ZZ Xenobiology']);
    $page = makeDuplicateExpertiseEntry($blueprint, ['title' => 'ZZ Visiting Sickbay']);

    $tree = duplicateExpertiseTree();
    $tree->tree([['entry' => $area->id(), 'children' => [['entry' => $page->id()]]]]);
    $tree->save();

    $copy = duplicateExpertiseEntry($page);

    expect($copy->id())->not->toBe($page->id())
        ->and($copy->published())->toBeFalse()
        ->and(mustBe(Blueprint::class, $copy->blueprint(), 'the blueprint of the copy')->handle())->toBe($blueprint)
        ->and(duplicateExpertiseParentId($copy))->toBe($area->id())
        ->and(duplicateExpertiseParentId($page))->toBe($area->id());
})->with(['basic_page', 'landing_page']);

it('duplicates a top-level Area of Expertise at the top level', function (): void {
    $area = makeDuplicateExpertiseEntry('clinical_expertise', ['title' => 'ZZ Xenobiology']);

    $tree = duplicateExpertiseTree();
    $tree->tree([['entry' => $area->id()]]);
    $tree->save();

    $copy = duplicateExpertiseEntry($area);

    expect($copy->id())->not->toBe($area->id())
        ->and($copy->published())->toBeFalse()
        ->and(duplicateExpertiseParentId($copy))->toBeNull();
});
