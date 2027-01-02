<?php

declare(strict_types=1);

use App\Services\PublishDependencies\PublishDependencyResolver;
use App\Services\PublishDependencies\PublishDependencyResult;
use Illuminate\Support\Collection as SupportCollection;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Stache;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Stache\Stores\CollectionEntriesStore;
use Statamic\Stache\Stores\EntriesStore;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Clinical\Support\ListIndexes;

/**
 * Which ids `PublishDependencyResolver::suppressedEntryIds()` gives, and that it builds no
 * entry to find them (#2540, #2816).
 *
 * The public clinical resources list asks for these ids on every view, so they come from the
 * Stache's indexes. Real entries in an isolated Stache, because
 * `PublishDependencyResolverTest` uses doubles and cannot show what the index answers.
 *
 * @command php artisan test --compact tests/Feature/Services/PublishDependencies/SuppressedDependentsQueryTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(PublishDependencyResolver::class);

/**
 * Persist an entry.
 *
 * @param  array<string, mixed>  $data
 */
function saveSuppressionEntry(string $collection, string $id, array $data = [], bool $published = true): void
{
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($id);
    $entry->published($published);
    $entry->data(['title' => $id, ...$data]);
    $entry->saveQuietly();
}

/**
 * The hidden ids, sorted, as a new request sees them. The answer must be the one
 * `resolve()` gives for each entry, which the redirect uses.
 *
 * @return list<string>
 */
function suppressedIds(): array
{
    Blink::flush();
    $hidden = (new PublishDependencyResolver)->suppressedEntryIds();
    sort($hidden);

    /** @var EntryQueryBuilder $query */
    $query = EntryFacade::query();
    $query->whereIn('collection', ['mission_logs', 'shuttle_logs']);
    /** @var SupportCollection<int, Entry> $entries */
    $entries = $query->get();

    $resolved = [];
    foreach ($entries as $entry) {
        if ((new PublishDependencyResolver)->resolve($entry) instanceof PublishDependencyResult) {
            $resolved[] = $entry->id();
        }
    }
    sort($resolved);
    expect($hidden)->toBe($resolved);

    return $hidden;
}

/**
 * Save a blueprint for a collection, with a source field unless `$policy` is false.
 */
function saveSuppressionBlueprint(string $collection, string $handle, string|false|null $policy = null): void
{
    $tether = ['type' => 'entries', 'collections' => ['crew'], 'select_across_sites' => true];
    /** @var Statamic\Fields\Blueprint $blueprint */
    $blueprint = Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        ...($policy === false ? [] : ['publish_depends_on' => array_filter([...$tether, 'suppression_policy' => $policy])]),
    ]);
    $blueprint->setHandle($handle);
    $blueprint->setNamespace("collections.{$collection}");
    $blueprint->save();
}

beforeEach(function (): void {
    // Before the collections, so none of them is first seen with a default blueprint
    saveSuppressionBlueprint('mission_logs', 'mission_log');
    saveSuppressionBlueprint('mission_logs', 'urgent', 'any');
    saveSuppressionBlueprint('mission_logs', 'note', false);
    saveSuppressionBlueprint('shuttle_logs', 'shuttle_log');

    foreach (['crew', 'mission_logs', 'shuttle_logs'] as $handle) {
        /** @var Collection $collection */
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'health']);
        $collection->save();
    }

    saveSuppressionEntry('crew', 'kirk', published: false);
    saveSuppressionEntry('crew', 'spock');
});

it('builds no entry once the indexes are built', function (): void {
    saveSuppressionEntry('mission_logs', 'down', ['publish_depends_on' => ['kirk']]);
    saveSuppressionEntry('mission_logs', 'live', ['publish_depends_on' => ['spock']]);
    saveSuppressionEntry('mission_logs', 'untied');
    expect(suppressedIds())->toBe(['down']);

    // A new request with an empty item cache has to read the file of each entry it builds
    Blink::flush();
    /** @var EntriesStore $entries */
    $entries = Stache::store('entries');
    /** @var SupportCollection<string, CollectionEntriesStore> $stores */
    $stores = $entries->stores();
    $built = [];
    foreach (['crew', 'mission_logs'] as $handle) {
        $store = Mockery::mock($entries->store($handle));
        $store->shouldReceive('getItem')->andReturnUsing(function (string $id) use (&$built): mixed {
            $built[] = $id;

            return null;
        });
        $stores->put($handle, $store);
    }

    expect((new PublishDependencyResolver)->suppressedEntryIds())->toBe(['down'])
        ->and($built)->toBe([]);

    // The control: the same stores record an entry that is built
    /** @var EntryQueryBuilder $query */
    $query = EntryFacade::query();
    $query->where('collection', 'crew');
    $query->where('id', 'spock');
    $query->get();
    expect($built)->toBe(['spock']);
});

it('hides an entry when all of its sources are down', function (): void {
    saveSuppressionEntry('mission_logs', 'deleted', ['publish_depends_on' => ['sulu']]);
    saveSuppressionEntry('mission_logs', 'both', ['publish_depends_on' => ['kirk', 'sulu']]);
    saveSuppressionEntry('mission_logs', 'mixed', ['publish_depends_on' => ['kirk', 'spock']]);
    saveSuppressionEntry('mission_logs', 'single', ['publish_depends_on' => 'kirk']);
    saveSuppressionEntry('mission_logs', 'emptied', ['publish_depends_on' => []]);
    saveSuppressionEntry('mission_logs', 'untied');

    expect(suppressedIds())->toBe(['both', 'deleted', 'single']);
});

it('hides an entry when the only source any entry names is deleted', function (): void {
    saveSuppressionEntry('mission_logs', 'deleted', ['publish_depends_on' => ['sulu']]);

    expect(suppressedIds())->toBe(['deleted']);
});

it('hides nothing when no entry names a source', function (): void {
    saveSuppressionEntry('mission_logs', 'untied');

    expect(suppressedIds())->toBe([]);
});

it('checks the entries after one that names no source or has no source field', function (): void {
    // The index lists entries by path, so these come before the hidden one
    saveSuppressionEntry('mission_logs', 'a-untied');
    saveSuppressionEntry('mission_logs', 'b-emptied', ['publish_depends_on' => []]);
    saveSuppressionEntry('mission_logs', 'c-no-field', ['publish_depends_on' => ['kirk'], 'blueprint' => 'note']);
    saveSuppressionEntry('mission_logs', 'd-down', ['publish_depends_on' => ['kirk']]);

    expect(suppressedIds())->toBe(['d-down']);
});

it('reads the entries of each collection apart when two share a blueprint name', function (): void {
    saveSuppressionBlueprint('shuttle_logs', 'mission_log');
    saveSuppressionEntry('mission_logs', 'mission', ['publish_depends_on' => ['kirk'], 'blueprint' => 'mission_log']);
    saveSuppressionEntry('shuttle_logs', 'shuttle', ['publish_depends_on' => ['kirk'], 'blueprint' => 'mission_log']);

    expect(suppressedIds())->toBe(['mission', 'shuttle']);

    config()->set('publish_dependencies.disabled_collections', ['mission_logs']);

    expect(suppressedIds())->toBe(['shuttle']);
});

it('asks for no status when no entry names a source', function (): void {
    saveSuppressionEntry('mission_logs', 'untied');
    Blink::flush();

    // No other query of this lookup reads the collection the sources live in
    /** @var EntriesStore $entries */
    $entries = Stache::store('entries');
    /** @var SupportCollection<string, CollectionEntriesStore> $stores */
    $stores = $entries->stores();
    $read = [];
    /** @var CollectionEntriesStore $store */
    $store = $entries->store('crew');
    $crew = Mockery::mock($store);
    $crew->shouldReceive('index')->andReturnUsing(function (string $name) use (&$read, $store): mixed {
        $read[] = $name;

        return $store->index($name);
    });
    $stores->put('crew', $crew);

    expect((new PublishDependencyResolver)->suppressedEntryIds())->toBe([])
        ->and($read)->toBe([]);

    // The control: a named source is looked up there
    saveSuppressionEntry('mission_logs', 'tied', ['publish_depends_on' => ['kirk']]);
    Blink::flush();
    expect((new PublishDependencyResolver)->suppressedEntryIds())->toBe(['tied'])
        ->and($read)->not->toBe([]);
});

it('uses the policy of the entry\'s own blueprint', function (): void {
    $sources = ['publish_depends_on' => ['kirk', 'spock']];
    saveSuppressionEntry('mission_logs', 'any-mixed', [...$sources, 'blueprint' => 'urgent']);
    saveSuppressionEntry('mission_logs', 'any-live', ['publish_depends_on' => ['spock'], 'blueprint' => 'urgent']);
    saveSuppressionEntry('mission_logs', 'all-mixed', $sources);
    saveSuppressionEntry('mission_logs', 'no-field', ['publish_depends_on' => ['kirk'], 'blueprint' => 'note']);

    expect(suppressedIds())->toBe(['any-mixed']);
});

it('counts a scheduled source as down', function (): void {
    /** @var Collection $crew */
    $crew = CollectionFacade::make('visitors');
    $crew->sites(['default']);
    $crew->dated(true);
    $crew->futureDateBehavior('private');
    $crew->pastDateBehavior('public');
    $crew->save();
    foreach (['later' => now()->addWeek(), 'earlier' => now()->subWeek()] as $id => $date) {
        /** @var Entry $entry */
        $entry = EntryFacade::make();
        $entry->collection('visitors');
        $entry->id($id);
        $entry->slug($id);
        $entry->date($date);
        $entry->saveQuietly();
    }
    saveSuppressionEntry('mission_logs', 'waiting', ['publish_depends_on' => ['later']]);
    saveSuppressionEntry('mission_logs', 'arrived', ['publish_depends_on' => ['earlier']]);

    expect(suppressedIds())->toBe(['waiting']);
});

it('looks in every collection with the field except a disabled one', function (): void {
    saveSuppressionEntry('mission_logs', 'mission', ['publish_depends_on' => ['kirk']]);
    saveSuppressionEntry('shuttle_logs', 'shuttle', ['publish_depends_on' => ['kirk']]);

    expect(suppressedIds())->toBe(['mission', 'shuttle']);

    config()->set('publish_dependencies.disabled_collections', ['mission_logs']);

    expect(suppressedIds())->toBe(['shuttle']);
});

it('reads indexes that a Stache warm builds for the clinical resources', function (): void {
    expect(ListIndexes::names()['clinical_resources'])->toContain('publish_depends_on', 'blueprint');
});

it('follows a source that is added or removed after the index was built', function (): void {
    saveSuppressionEntry('mission_logs', 'first', ['publish_depends_on' => ['kirk']]);
    saveSuppressionEntry('mission_logs', 'second');

    expect(suppressedIds())->toBe(['first']);

    saveSuppressionEntry('mission_logs', 'first');
    saveSuppressionEntry('mission_logs', 'second', ['publish_depends_on' => ['kirk']]);

    expect(suppressedIds())->toBe(['second']);
});

it('hides a localized entry that takes its source from its origin', function (): void {
    saveSuppressionEntry('mission_logs', 'origin', ['publish_depends_on' => ['kirk']]);

    /** @var Entry $origin */
    $origin = EntryFacade::find('origin');
    /** @var Entry $localization */
    $localization = $origin->makeLocalization('health');
    $localization->id('localized');
    $localization->saveQuietly();

    expect(suppressedIds())->toBe(['localized', 'origin']);

    // Saving the origin saves its localizations, so the index follows the inherited value
    $origin->set('publish_depends_on', ['spock']);
    $origin->saveQuietly();

    expect(suppressedIds())->toBe([]);
});
