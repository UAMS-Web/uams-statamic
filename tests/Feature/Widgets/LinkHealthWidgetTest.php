<?php

declare(strict_types=1);

use App\Services\LinkHealth\ContentItemType;
use App\Services\LinkHealth\LinkKind;
use App\Services\LinkHealth\LinkOccurrence;
use App\Services\LinkHealth\ProbeOutcome;
use App\Services\LinkHealth\RunStore;
use App\Widgets\LinkHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\View\View;
use Statamic\Auth\File\User as FileUser;
use Statamic\Auth\PermissionCache;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Tests\Support\StacheIsolatedTestCase;

use function Pest\Laravel\actingAs;

/**
 * The Link Health dashboard widget (#175): the selected site's broken links, from the last full scan.
 *
 * @command  php artisan test --compact tests/Feature/Widgets/LinkHealthWidgetTest.php
 */
uses(StacheIsolatedTestCase::class, RefreshDatabase::class);

covers(LinkHealth::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-28 12:00:00');
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake();

    // The database is rolled back after each test, so run ids repeat. A store shared between tests
    // would hand one test the view another cached for the same run
    config(['cache.default' => 'array']);

    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'kirk' => ['name' => 'Kirk Health', 'url' => 'http://localhost/', 'locale' => 'en_US'],
        'spock' => ['name' => 'Spock College', 'url' => 'http://localhost/spock/', 'locale' => 'en_US'],
    ]);
});

/**
 * Sign in a user with the given permissions, held in Statamic's own per-user cache so that no role
 * is written to the tracked roles file.
 *
 * @param  list<string>  $permissions
 */
function linkHealthWidgetUser(string $id, array $permissions): void
{
    $user = mustBe(FileUser::class, User::make(), 'a user');
    $user->id($id);
    $user->email($id.'@example.test');
    app(PermissionCache::class)->put($id, collect(['access cp', ...$permissions]));
    actingAs($user);
}

/**
 * Store a finished full run. Each link is `[entry id, site, outcome]`.
 *
 * @param  list<array{string, string, ProbeOutcome}>  $links
 * @param  list<int>  $newlyBroken  Positions in the list.
 */
function linkHealthWidgetRun(array $links, array $newlyBroken = [], bool $sections = false): void
{
    $outcomes = [];
    $occurrences = [];

    foreach ($links as $index => [$id, $site, $outcome]) {
        $key = "entry:pages:{$id}:{$site}:body.{$index}";
        $outcomes[$key] = $outcome;
        $occurrences[$key] = new LinkOccurrence(ContentItemType::Entry, 'pages', $id, $site, 'body', [$index], '/gone', LinkKind::Internal, false);
    }

    $store = app(RunStore::class);
    $run = $store->record($outcomes, occurrences: $occurrences, anchors: $sections);
    $keys = array_keys($outcomes);
    $store->complete($run, array_map(static fn (int $index): string => $keys[$index], $newlyBroken), []);
}

function linkHealthWidgetHtml(): string
{
    $html = (new LinkHealth)->html();

    return $html instanceof View ? $html->render() : $html;
}

/**
 * Save an entry on the `kirk` site.
 */
function linkHealthWidgetEntry(string $id, string $title): EntryItem
{
    $collection = mustBe(Collection::class, CollectionFacade::make('pages'), 'a collection');
    $collection->sites(['kirk']);
    $collection->save();

    $entry = mustBe(EntryItem::class, Entry::make(), 'an entry');
    $entry->collection('pages');
    $entry->id($id);
    $entry->slug($id);
    $entry->locale('kirk');
    $entry->data(['title' => $title]);
    $entry->saveQuietly();

    return $entry;
}

it('is listed on the Control Panel dashboard', function (): void {
    expect(config('statamic.cp.widgets'))->toContain('link_health');
});

it('shows the selected site only, newly broken apart, and links to the report for it', function (): void {
    linkHealthWidgetRun([
        ['mccoy', 'kirk', ProbeOutcome::Broken],
        ['mccoy', 'kirk', ProbeOutcome::Unreachable],
        ['scotty', 'kirk', ProbeOutcome::Broken],
        ['sulu', 'kirk', ProbeOutcome::Redirected],
        ['chapel', 'spock', ProbeOutcome::Broken],
    ], [2]);
    linkHealthWidgetUser('uhura', ['super']);

    $html = linkHealthWidgetHtml();

    expect($html)->toContain('Kirk Health')
        ->toContain('3 broken, 1 of them since the scan before.')
        // The entry with the most broken links comes first
        ->toMatch('/mccoy.*\(2\).*scotty.*\(1\)/s')
        ->toContain('site=kirk')
        ->toContain('outcome=broken')
        ->and($html)->not->toContain('chapel')
        ->and($html)->not->toContain('sulu');

    // Another site, once it is the one selected
    Site::setSelected('spock');

    expect(linkHealthWidgetHtml())->toContain('Spock College')
        ->toContain('1 broken, 0 of them since the scan before.')
        ->toContain('chapel')
        ->toContain('site=spock');
});

it('lists no more than the five entries with the most broken links', function (): void {
    linkHealthWidgetRun(array_map(
        static fn (int $number): array => ["ensign-{$number}", 'kirk', ProbeOutcome::Broken],
        range(1, 6),
    ));
    linkHealthWidgetUser('uhura', ['super']);

    expect(substr_count(linkHealthWidgetHtml(), '<li>'))->toBe(5);
});

it('counts the full scan, not a later scan for page sections', function (): void {
    linkHealthWidgetRun([['mccoy', 'kirk', ProbeOutcome::Broken]]);
    linkHealthWidgetRun([
        ['sulu', 'kirk', ProbeOutcome::MissingAnchor],
        ['rand', 'kirk', ProbeOutcome::MissingAnchor],
    ], sections: true);
    linkHealthWidgetUser('uhura', ['super']);

    expect(linkHealthWidgetHtml())->toContain('1 broken, 0 of them since the scan before.')
        ->not->toContain('sulu');
});

it('checks no link and starts no scan', function (): void {
    linkHealthWidgetRun([['mccoy', 'kirk', ProbeOutcome::Broken]]);
    linkHealthWidgetUser('uhura', ['super']);
    linkHealthWidgetHtml();

    Http::assertNothingSent();
    Queue::assertNothingPushed();
    expect(DB::table('link_health_runs')->count())->toBe(1);
});

it('shows nothing to a user who may not see the findings of the site', function (?array $permissions): void {
    linkHealthWidgetRun([['mccoy', 'kirk', ProbeOutcome::Broken]]);

    if ($permissions !== null) {
        /** @var list<string> $permissions */
        linkHealthWidgetUser('rand', $permissions);
    }

    expect(linkHealthWidgetHtml())->toBe('');
})->with([
    'nobody signed in' => [null],
    'no access to the utility' => [['access kirk site']],
    'no access to the site' => [['access link_health utility', 'access spock site']],
]);

it('never shows one user what was cached for another', function (): void {
    $entry = linkHealthWidgetEntry('mccoy', 'Sickbay');
    linkHealthWidgetRun([['mccoy', 'kirk', ProbeOutcome::Broken]]);
    $editUrl = mustBeString($entry->editUrl(), 'an edit link');

    linkHealthWidgetUser('uhura', ['super']);
    expect(linkHealthWidgetHtml())->toContain('Sickbay')->toContain($editUrl);

    // This one may see the site's findings and may not open the entry
    linkHealthWidgetUser('rand', ['access link_health utility', 'access kirk site']);
    expect(linkHealthWidgetHtml())->toContain('mccoy')->not->toContain('Sickbay')->not->toContain($editUrl);
});

it('keeps one user\'s view until the time set, or until the next scan', function (): void {
    config(['link_health.widget.cache_ttl' => 60]);
    linkHealthWidgetRun([['mccoy', 'kirk', ProbeOutcome::Broken]]);
    linkHealthWidgetUser('uhura', ['super']);
    linkHealthWidgetHtml();
    DB::table('link_health_occurrences')->update(['outcome' => 'healthy']);

    expect(linkHealthWidgetHtml())->toContain('1 broken');

    Carbon::setTestNow('2026-12-28 12:01:01');
    expect(linkHealthWidgetHtml())->toContain('0 broken');

    linkHealthWidgetRun([['mccoy', 'kirk', ProbeOutcome::Broken], ['scotty', 'kirk', ProbeOutcome::Broken]]);
    expect(linkHealthWidgetHtml())->toContain('2 broken');
});

it('shows nothing when no site is selected', function (): void {
    linkHealthWidgetRun([['mccoy', 'kirk', ProbeOutcome::Broken]]);
    linkHealthWidgetUser('uhura', ['super']);
    Site::partialMock()->shouldReceive('selected')->andReturnNull();

    expect(linkHealthWidgetHtml())->toBe('');
});

it('caches under its own name, for one run, site and user', function (): void {
    linkHealthWidgetRun([['mccoy', 'kirk', ProbeOutcome::Broken]]);
    linkHealthWidgetUser('uhura', ['super']);
    linkHealthWidgetHtml();
    $run = DB::table('link_health_runs')->max('id');
    $run = is_numeric($run) ? (int) $run : 0;

    expect(Cache::has('link_health_widget:'.hash('sha256', serialize([$run, 'kirk', 'uhura']))))->toBeTrue();
});

it('says that nothing is known before the first full scan', function (): void {
    linkHealthWidgetUser('uhura', ['super']);

    expect(linkHealthWidgetHtml())->toContain('data-link-health-state="not-run"')
        ->not->toContain('0 broken');
});

it('says when the last scan finished, and marks an old one', function (string $now, bool $stale): void {
    linkHealthWidgetRun([]);
    linkHealthWidgetUser('uhura', ['super']);
    Carbon::setTestNow($now);

    $html = linkHealthWidgetHtml();

    expect($html)->toContain('Last scan finished 3 days ago.')
        ->and(str_contains($html, 'data-link-health-state="stale"'))->toBe($stale);
})->with([
    'on the limit' => ['2026-12-31 12:00:00', false],
    'past the limit' => ['2026-12-31 12:00:01', true],
]);
