<?php

declare(strict_types=1);

use App\Services\PublishDependencies\PublishDependencyResolver;
use App\Services\PublishDependencies\PublishDependencyResult;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Tests\Support\StacheIsolatedTestCase;

/**
 * Which entries `PublishDependencyResolver::suppressedEntryIds()` loads (#2540).
 *
 * The public clinical resources list asks for these ids on every view, so an entry that
 * names no source must be left out by the index and not by reading it. Real entries in an
 * isolated Stache, because `PublishDependencyResolverTest` uses doubles and cannot show
 * what the index answers.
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
 * The hidden ids and the ids of the entries read to find them, each sorted, as a new request sees them.
 *
 * @return array{hidden: list<string>, read: list<string>}
 */
function suppressionListing(): array
{
    Blink::flush();

    // A resolver that records the id of each entry the listing query hands to it
    $resolver = new class extends PublishDependencyResolver
    {
        /** @var list<string> */
        public array $read = [];

        public function resolve(Entry $entry): ?PublishDependencyResult
        {
            $id = $entry->id();
            if (is_string($id)) {
                $this->read[] = $id;
            }

            return parent::resolve($entry);
        }
    };
    $hidden = $resolver->suppressedEntryIds();
    $read = $resolver->read;
    sort($hidden);
    sort($read);

    return ['hidden' => $hidden, 'read' => $read];
}

beforeEach(function (): void {
    // Before the collections, so none of them is first seen with a default blueprint
    /** @var Statamic\Fields\Blueprint $blueprint */
    $blueprint = Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        'publish_depends_on' => ['type' => 'entries', 'collections' => ['crew'], 'select_across_sites' => true],
    ]);
    $blueprint->setHandle('mission_log');
    $blueprint->setNamespace('collections.mission_logs');
    $blueprint->save();

    foreach (['crew', 'mission_logs'] as $handle) {
        /** @var Collection $collection */
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default', 'health']);
        $collection->save();
    }

    saveSuppressionEntry('crew', 'kirk', published: false);
    saveSuppressionEntry('crew', 'spock');
});

it('reads only the entries that name a source', function (): void {
    saveSuppressionEntry('mission_logs', 'down', ['publish_depends_on' => ['kirk']]);
    saveSuppressionEntry('mission_logs', 'live', ['publish_depends_on' => ['spock']]);
    saveSuppressionEntry('mission_logs', 'deleted', ['publish_depends_on' => ['sulu']]);
    saveSuppressionEntry('mission_logs', 'emptied', ['publish_depends_on' => []]);
    saveSuppressionEntry('mission_logs', 'untied');

    expect(suppressionListing())->toBe([
        'hidden' => ['deleted', 'down'],
        'read' => ['deleted', 'down', 'live'],
    ]);
});

it('follows a source that is added or removed after the index was built', function (): void {
    saveSuppressionEntry('mission_logs', 'first', ['publish_depends_on' => ['kirk']]);
    saveSuppressionEntry('mission_logs', 'second');

    expect(suppressionListing()['hidden'])->toBe(['first']);

    saveSuppressionEntry('mission_logs', 'first');
    saveSuppressionEntry('mission_logs', 'second', ['publish_depends_on' => ['kirk']]);

    expect(suppressionListing())->toBe(['hidden' => ['second'], 'read' => ['second']]);
});

it('hides a localized entry that takes its source from its origin', function (): void {
    saveSuppressionEntry('mission_logs', 'origin', ['publish_depends_on' => ['kirk']]);

    /** @var Entry $origin */
    $origin = EntryFacade::find('origin');
    /** @var Entry $localization */
    $localization = $origin->makeLocalization('health');
    $localization->id('localized');
    $localization->saveQuietly();

    expect(suppressionListing()['hidden'])->toBe(['localized', 'origin']);

    // Saving the origin saves its localizations, so the index follows the inherited value
    $origin->set('publish_depends_on', ['spock']);
    $origin->saveQuietly();

    expect(suppressionListing()['hidden'])->toBe([]);
});
