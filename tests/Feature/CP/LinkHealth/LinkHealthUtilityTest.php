<?php

declare(strict_types=1);

use App\Http\Controllers\CP\LinkHealth\LinkHealthController;
use App\Jobs\ScanLinkHealth;
use App\Services\LinkHealth\ContentItemType;
use App\Services\LinkHealth\Dismissals\DismissalScope;
use App\Services\LinkHealth\Dismissals\DismissalStore;
use App\Services\LinkHealth\Dismissals\FindingDismissal;
use App\Services\LinkHealth\Dismissals\LinkFinding;
use App\Services\LinkHealth\LinkKind;
use App\Services\LinkHealth\LinkOccurrence;
use App\Services\LinkHealth\LinkTarget;
use App\Services\LinkHealth\ProbeOutcome;
use App\Services\LinkHealth\RedirectChange;
use App\Services\LinkHealth\Report\LinkHealthReport;
use App\Services\LinkHealth\Report\ReportFilters;
use App\Services\LinkHealth\Report\ReportItemLinker;
use App\Services\LinkHealth\Report\ReportKind;
use App\Services\LinkHealth\Report\ReportOutcome;
use App\Services\LinkHealth\Report\ReportRow;
use App\Services\LinkHealth\ResolutionState;
use App\Services\LinkHealth\RunStore;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Statamic\Auth\File\User as FileUser;
use Statamic\Auth\PermissionCache;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\CP\Toast;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Facades\User;
use Statamic\Globals\GlobalSet as GlobalSetItem;
use Statamic\Globals\Variables;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Taxonomy as TaxonomyItem;
use Statamic\Taxonomies\Term as TermItem;
use Tests\Support\StacheIsolatedTestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

/**
 * The Link Health utility (#174): who may open it, which sites' links it shows, how it is narrowed,
 * and what may be done from it. The scan that fills it is covered by `LinkHealthScanTest`.
 *
 * @command  php artisan test --compact tests/Feature/CP/LinkHealth/LinkHealthUtilityTest.php
 */
uses(StacheIsolatedTestCase::class, RefreshDatabase::class);

covers(
    LinkHealthController::class,
    LinkHealthReport::class,
    ReportFilters::class,
    ReportItemLinker::class,
    ReportKind::class,
    ReportOutcome::class,
    ReportRow::class,
);

beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);

    // The layout loads the Control Panel bundle, which this job does not build
    withoutVite();

    // Opening the report must request nothing
    Http::preventStrayRequests();
    Http::fake();

    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'kirk' => ['name' => 'Kirk Health', 'url' => 'http://localhost/', 'locale' => 'en_US'],
        'spock' => ['name' => 'Spock College', 'url' => 'http://localhost/spock/', 'locale' => 'en_US'],
    ]);
});

/**
 * A user with the given permissions, held in Statamic's own per-user cache so that no role is
 * written to the tracked roles file.
 *
 * @param  list<string>  $permissions
 */
function linkHealthUser(array $permissions, string $id = 'uhura'): FileUser
{
    $user = mustBe(FileUser::class, User::make(), 'a user');
    $user->id($id);
    $user->email($id.'@example.test');
    $user->set('name', ucfirst($id));
    app(PermissionCache::class)->put($id, collect(['access cp', ...$permissions]));

    return $user;
}

function linkHealthSuperUser(): FileUser
{
    $user = linkHealthUser(['super'], 'kirk');
    $user->makeSuper();

    return $user;
}

/**
 * A user who may open the utility for one site, and dismiss from it.
 */
function linkHealthSiteUser(string $site = 'kirk'): FileUser
{
    return linkHealthUser(['access link_health utility', "access {$site} site", DismissalStore::PERMISSION]);
}

/**
 * Store a finished full run. Each link is `[outcome, overrides]`, by the id of its entry.
 *
 * @param  array<string, array{0: ProbeOutcome|ResolutionState, site?: string, collection?: string, kind?: LinkKind, value?: string}>  $links
 * @param  list<string>  $newlyBroken  Entry ids.
 * @param  array<string, FindingDismissal>  $dismissals  By occurrence key.
 */
function linkHealthRun(array $links, array $newlyBroken = [], array $dismissals = [], bool $skippedExternal = false, bool $sections = false): int
{
    $outcomes = [];
    $values = [];
    $occurrences = [];

    foreach ($links as $id => $link) {
        $key = linkHealthKey($id);
        $outcomes[$key] = $link[0];
        $values[$key] = $link['value'] ?? "https://example.com/{$id}";
        $occurrences[$key] = new LinkOccurrence(
            ContentItemType::Entry,
            $link['collection'] ?? 'pages',
            $id,
            $link['site'] ?? 'kirk',
            'page_builder',
            [2, 'cta', 'url'],
            $values[$key],
            $link['kind'] ?? LinkKind::External,
            false,
        );
    }

    $store = app(RunStore::class);
    $run = $store->record($outcomes, $values, occurrences: $occurrences, skippedExternal: $skippedExternal, anchors: $sections);
    $store->complete($run, array_map(linkHealthKey(...), $newlyBroken), $dismissals);

    return $run;
}

function linkHealthKey(string $id): string
{
    return "entry:pages:{$id}:page_builder.2.cta.url";
}

/**
 * The address of one of the utility's routes.
 *
 * @param  array<string, mixed>  $query
 */
function linkHealthRoute(string $name, array $query = []): string
{
    return mustBeString(cp_route($name, $query), 'a route');
}

/**
 * The stored row id of one entry's link in the newest run.
 */
function linkHealthRowId(string $id): int
{
    $row = DB::table('link_health_occurrences')->where('item_id', $id)->max('id');

    return is_numeric($row) ? (int) $row : 0;
}

/**
 * The entry ids the report lists for a query string, in order.
 *
 * @param  array<string, mixed>  $query
 * @return list<string>
 */
function linkHealthListed(array $query = []): array
{
    $listed = [];

    get(linkHealthRoute('utilities.link-health', $query))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$listed): void {
            $page->component('uams::LinkHealth', false);

            foreach (mustBeArray(data_get($page->toArray(), 'props.list.rows'), 'the rows') as $row) {
                // No entry exists for these rows, so each is titled by its id
                $listed[] = mustBeString(mustBeArray($row, 'a row')['title'] ?? null, 'a title');
            }
        });

    return $listed;
}

it('says there is no finished scan rather than failing', function (): void {
    actingAs(linkHealthSuperUser());

    // One that never finished, and one that skipped external links, are not the report
    app(RunStore::class)->record([linkHealthKey('scotty') => ProbeOutcome::Broken]);
    linkHealthRun(['sulu' => [ProbeOutcome::Broken]], skippedExternal: true);

    get(linkHealthRoute('utilities.link-health'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('uams::LinkHealth', false)
            ->where('run', null)
            ->where('list', null));
});

it('refuses a Control Panel user without the utility permission', function (string $method, string $route): void {
    linkHealthRun(['scotty' => [ProbeOutcome::Broken]]);
    Queue::fake();
    actingAs(linkHealthUser(['access kirk site', 'access spock site', DismissalStore::PERMISSION]));

    // Statamic sends a refused Control Panel page back with a notice, and answers JSON with a 403
    $response = $method === 'get'
        ? get(linkHealthRoute($route), ['Accept' => 'application/json'])
        : post(linkHealthRoute($route), ['id' => linkHealthRowId('scotty'), 'scope' => 'occurrence'], ['Accept' => 'application/json']);

    $response->assertForbidden();
    Queue::assertNothingPushed();
    expect(app(DismissalStore::class)->list())->toBe([]);
})->with([
    'the report' => ['get', 'utilities.link-health'],
    'the dismissals' => ['get', 'utilities.link-health.dismissals'],
    'a dismissal' => ['post', 'utilities.link-health.dismiss'],
    'a withdrawal' => ['post', 'utilities.link-health.revoke'],
    'a scan' => ['post', 'utilities.link-health.scan'],
]);

it('shows each link with its place, its result and why, and requests nothing', function (): void {
    linkHealthRun(['scotty' => [ProbeOutcome::Broken, 'value' => 'https://example.com/<b>warp</b>']], ['scotty']);
    actingAs(linkHealthSuperUser());

    get(linkHealthRoute('utilities.link-health'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.total', 1)
            ->where('list.rows.0.value', 'https://example.com/<b>warp</b>')
            ->where('list.rows.0.outcome', 'broken')
            ->where('list.rows.0.location', 'page_builder.2.cta.url')
            ->where('list.rows.0.container', 'pages')
            ->where('list.rows.0.site', 'Kirk Health')
            ->where('list.rows.0.newly_broken', true)
            // The entry is gone, so there is nothing to open
            ->where('list.rows.0.title', 'scotty')
            ->where('list.rows.0.edit_url', null)
            ->etc());

    Http::assertNothingSent();
});

it('names a row by its entry and links to it, for a user who may open the entry', function (bool $super): void {
    $collection = mustBe(Collection::class, CollectionFacade::make('pages'), 'a collection');
    $collection->sites(['kirk']);
    $collection->save();

    $entry = mustBe(EntryItem::class, Entry::make(), 'an entry');
    $entry->collection('pages');
    $entry->id('scotty');
    $entry->slug('scotty');
    $entry->locale('kirk');
    $entry->data(['title' => 'Engineering']);
    $entry->saveQuietly();

    linkHealthRun(['scotty' => [ProbeOutcome::Broken]]);
    actingAs($super ? linkHealthSuperUser() : linkHealthSiteUser());

    get(linkHealthRoute('utilities.link-health'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.rows.0.title', $super ? 'Engineering' : 'scotty')
            ->where('list.rows.0.edit_url', $super ? $entry->editUrl() : null)
            ->etc());
})->with(['one who may' => [true], 'one who may not' => [false]]);

it('leaves out links that work and links that were not checked', function (): void {
    linkHealthRun([
        'scotty' => [ProbeOutcome::Healthy],
        'sulu' => [ResolutionState::Ok],
        'chekov' => [ResolutionState::NotChecked],
        'mccoy' => [ResolutionState::Missing],
    ]);
    actingAs(linkHealthSuperUser());

    expect(linkHealthListed())->toBe(['mccoy']);
});

it('narrows by each filter, and by several together', function (array $query, array $expected): void {
    $dismissed = mustBeDismissal('rand');
    linkHealthRun([
        'chapel' => [ResolutionState::Unpublished, 'kind' => LinkKind::Internal],
        'chekov' => [ProbeOutcome::Unverifiable, 'collection' => 'posts'],
        'mccoy' => [ProbeOutcome::Redirected],
        'rand' => [ProbeOutcome::Broken],
        'scotty' => [ProbeOutcome::Unreachable],
        'spock' => [ResolutionState::Missing, 'site' => 'spock', 'kind' => LinkKind::EntryReference],
        'sulu' => [ProbeOutcome::Refused],
    ], ['spock'], [linkHealthKey('rand') => $dismissed]);
    actingAs(linkHealthSuperUser());

    /** @var array<string, mixed> $query */
    expect(linkHealthListed($query))->toBe($expected);
})->with([
    'none: newly broken first, dismissed left out' => [[], ['spock', 'chapel', 'chekov', 'mccoy', 'scotty', 'sulu']],
    'broken, in every form' => [['outcome' => 'broken'], ['spock', 'chapel', 'scotty']],
    'redirected' => [['outcome' => 'redirected'], ['mccoy']],
    'unverifiable' => [['outcome' => 'unverifiable'], ['chekov']],
    'refused' => [['outcome' => 'refused'], ['sulu']],
    'dismissed' => [['outcome' => 'dismissed'], ['rand']],
    'a path on this site' => [['kind' => 'internal'], ['chapel']],
    'a chosen entry' => [['kind' => 'reference'], ['spock']],
    'one site' => [['site' => 'spock'], ['spock']],
    'one collection' => [['collection' => 'posts'], ['chekov']],
    'newly broken' => [['newly_broken' => '1'], ['spock']],
    'broken on one site' => [['outcome' => 'broken', 'site' => 'kirk'], ['chapel', 'scotty']],
    'nothing matches both' => [['outcome' => 'redirected', 'collection' => 'posts'], []],
    'a value that is no filter' => [['outcome' => 'warp', 'site' => ['kirk']], ['spock', 'chapel', 'chekov', 'mccoy', 'scotty', 'sulu']],
]);

/**
 * A standing dismissal of one entry's broken link, as the scan hands it to the run store.
 */
function mustBeDismissal(string $id): FindingDismissal
{
    $finding = new LinkFinding(linkHealthKey($id), "https://example.com/{$id}", ProbeOutcome::Broken->value);
    $store = app(DismissalStore::class);
    $store->dismiss($finding, DismissalScope::Occurrence, linkHealthSuperUser(), 'Known');

    return $store->cover([$finding])[$finding->occurrenceKey];
}

it('shows a site user the links of that site only, whatever the query asks for', function (): void {
    linkHealthRun([
        'mccoy' => [ProbeOutcome::Broken],
        'spock' => [ProbeOutcome::Broken, 'site' => 'spock', 'collection' => 'science'],
    ]);
    actingAs(linkHealthSiteUser());

    expect(linkHealthListed())->toBe(['mccoy'])
        ->and(linkHealthListed(['site' => 'spock']))->toBe([])
        ->and(linkHealthListed(['collection' => 'science']))->toBe([]);

    get(linkHealthRoute('utilities.link-health'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sites', ['kirk' => 'Kirk Health'])
            ->where('collections', ['pages'])
            ->where('run.counts.broken', 1)
            ->where('can.everywhere', false)
            ->etc());
});

it('cuts pages in the database and keeps a page number in range', function (): void {
    $links = [];

    foreach (range(1, LinkHealthReport::PER_PAGE + 1) as $number) {
        $links[sprintf('ensign-%02d', $number)] = [ProbeOutcome::Broken];
    }

    linkHealthRun($links);
    actingAs(linkHealthSuperUser());

    expect(linkHealthListed())->toHaveCount(LinkHealthReport::PER_PAGE)
        ->and(linkHealthListed(['page' => 2]))->toBe(['ensign-26'])
        ->and(linkHealthListed(['page' => 99]))->toBe(['ensign-26'])
        ->and(linkHealthListed(['page' => 0])[0])->toBe('ensign-01');

    get(linkHealthRoute('utilities.link-health'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.total', LinkHealthReport::PER_PAGE + 1)
            ->where('list.pages', 2)
            ->etc());
});

it('counts the last run and the full run before it, a dismissed link once', function (): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    linkHealthRun([
        'mccoy' => [ProbeOutcome::Broken],
        'rand' => [ProbeOutcome::Broken],
        'scotty' => [ResolutionState::Missing],
        'sulu' => [ProbeOutcome::Redirected],
    ], ['scotty'], [linkHealthKey('rand') => mustBeDismissal('rand')]);
    // Neither of these is a full run
    app(RunStore::class)->complete(app(RunStore::class)->record([], site: 'kirk'), [], []);
    linkHealthRun([], skippedExternal: true);
    actingAs(linkHealthSuperUser());

    $none = ['broken' => 0, 'redirected' => 0, 'unverifiable' => 0, 'refused' => 0, 'dismissed' => 0, 'newly_broken' => 0];

    get(linkHealthRoute('utilities.link-health'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('run.counts', [...$none, 'broken' => 2, 'redirected' => 1, 'dismissed' => 1, 'newly_broken' => 1])
            ->where('run.previous', [...$none, 'broken' => 1])
            ->etc());
});

it('dismisses a link in the state the scan stored, and the row says so at once', function (): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    actingAs(linkHealthSiteUser());

    // The state in the request is ignored: only the stored one can be accepted
    post(linkHealthRoute('utilities.link-health.dismiss'), [
        'id' => linkHealthRowId('mccoy'),
        'scope' => 'occurrence',
        'reason' => 'The archive is closed',
        'outcome' => 'healthy',
    ])->assertRedirect();

    $standing = app(DismissalStore::class)->list(standing: true);

    expect($standing)->toHaveCount(1)
        ->and($standing[0]->occurrenceKey)->toBe(linkHealthKey('mccoy'))
        ->and($standing[0]->outcome)->toBe('broken')
        ->and($standing[0]->reason)->toBe('The archive is closed')
        ->and($standing[0]->dismissedByName)->toBe('Uhura');

    get(linkHealthRoute('utilities.link-health'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.rows.0.dismissal.stands', true)
            ->where('list.rows.0.dismissal.by', 'Uhura')
            ->where('list.rows.0.dismissal.reason', 'The archive is closed')
            ->etc());
});

it('shows the scan for sections apart from the scan of every link', function (): void {
    linkHealthRun(['sulu' => [ProbeOutcome::MissingAnchor]], sections: true);
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    linkHealthRun(['sulu' => [ProbeOutcome::MissingAnchor], 'rand' => [ProbeOutcome::MissingAnchor]], ['rand'], sections: true);
    actingAs(linkHealthSuperUser());

    expect(linkHealthListed())->toBe(['mccoy'])
        ->and(linkHealthListed(['sections' => '1']))->toBe(['rand', 'sulu']);

    get(linkHealthRoute('utilities.link-health'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('run.counts.broken', 1)
            ->where('run.previous', null)
            ->where('filters.sections', false)
            ->where('explanation', null)
            ->etc());

    get(linkHealthRoute('utilities.link-health', ['sections' => '1']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('run.counts.broken', 2)
            ->where('run.previous.broken', 1)
            ->where('filters.sections', true)
            ->where('explanation', ProbeOutcome::MissingAnchor->explanation())
            ->etc());
});

it('dismisses a missing section, and leaves the same link in the other report alone', function (): void {
    linkHealthRun(['sulu' => [ProbeOutcome::MissingAnchor]], sections: true);
    $section = linkHealthRowId('sulu');
    linkHealthRun(['sulu' => [ProbeOutcome::Redirected]]);
    actingAs(linkHealthSiteUser());

    post(linkHealthRoute('utilities.link-health.dismiss'), ['id' => $section, 'scope' => 'occurrence'])->assertRedirect();

    $standing = app(DismissalStore::class)->list(standing: true);

    expect($standing)->toHaveCount(1)
        ->and($standing[0]->outcome)->toBe('missing_anchor');

    get(linkHealthRoute('utilities.link-health', ['sections' => '1']))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('list.rows.0.dismissal.stands', true)->etc());

    get(linkHealthRoute('utilities.link-health'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('list.rows.0.dismissal', null)->etc());
});

it('refuses a dismissal the user may not make', function (string $case, int $status): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    actingAs($case === 'no permission'
        ? linkHealthUser(['access link_health utility', 'access kirk site'])
        : linkHealthSiteUser());

    post(linkHealthRoute('utilities.link-health.dismiss'), [
        'id' => linkHealthRowId('mccoy'),
        'scope' => $case === 'everywhere' ? 'url' : 'occurrence',
    ], ['Accept' => 'application/json'])->assertStatus($status);

    expect(app(DismissalStore::class)->list())->toBe([]);
})->with([
    'without the dismissal permission' => ['no permission', 403],
    'an address everywhere, from one site' => ['everywhere', 403],
]);

it('dismisses nothing for a row that is not in the latest scan on a site the user may see, and says so', function (string $id): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    $old = linkHealthRowId('mccoy');
    linkHealthRun([
        'mccoy' => [ProbeOutcome::Broken],
        'spock' => [ProbeOutcome::Broken, 'site' => 'spock'],
    ]);
    actingAs(linkHealthSiteUser());

    post(linkHealthRoute('utilities.link-health.dismiss'), [
        'id' => $id === 'old' ? $old : linkHealthRowId('spock'),
        'scope' => 'occurrence',
    ])->assertRedirect();

    $toasts = Toast::toArray();

    expect(app(DismissalStore::class)->list())->toBe([])
        ->and($toasts)->toHaveCount(1)
        ->and(data_get($toasts, '0.type'))->toBe('error')
        ->and(data_get($toasts, '0.message'))->toContain('nothing was dismissed');
})->with(['a scan finished since' => ['old'], 'a link on another site' => ['another site']]);

it('tells only a user of every site who dismissed an address everywhere, and why', function (bool $super): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    app(DismissalStore::class)->dismiss(
        new LinkFinding(linkHealthKey('mccoy'), 'https://example.com/mccoy', ProbeOutcome::Broken->value),
        DismissalScope::Url,
        linkHealthSuperUser(),
        'Spock College asked for it',
    );
    actingAs($super ? linkHealthSuperUser() : linkHealthSiteUser());

    get(linkHealthRoute('utilities.link-health'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.rows.0.dismissal.stands', true)
            ->where('list.rows.0.dismissal.by', $super ? 'Kirk' : null)
            ->where('list.rows.0.dismissal.reason', $super ? 'Spock College asked for it' : null)
            ->etc());
})->with(['every site' => [true], 'one site' => [false]]);

it('sets apart a redirect to the same address in another form', function (): void {
    $keys = [linkHealthKey('scotty'), linkHealthKey('sulu')];
    $places = [];

    foreach (['scotty', 'sulu'] as $id) {
        $places[linkHealthKey($id)] = new LinkOccurrence(
            ContentItemType::Entry,
            'pages',
            $id,
            'kirk',
            'page_builder',
            [2, 'cta', 'url'],
            "http://example.com/{$id}",
            LinkKind::External,
            false,
        );
    }

    $store = app(RunStore::class);
    $run = $store->record(array_fill_keys($keys, ProbeOutcome::Redirected), targets: [
        $keys[0] => new LinkTarget(200, 'https://example.com/scotty', 1, RedirectChange::Cosmetic),
        $keys[1] => new LinkTarget(200, 'https://example.com/helm', 1, RedirectChange::Substantive),
    ], occurrences: $places);
    $store->complete($run, [], []);
    actingAs(linkHealthSuperUser());

    get(linkHealthRoute('utilities.link-health'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.rows.0.cosmetic_redirect', true)
            ->where('list.rows.1.cosmetic_redirect', false)
            ->etc());
});

it('lets a user of every site dismiss an address everywhere', function (): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    actingAs(linkHealthSuperUser());

    post(linkHealthRoute('utilities.link-health.dismiss'), ['id' => linkHealthRowId('mccoy'), 'scope' => 'url'])->assertRedirect();

    expect(app(DismissalStore::class)->list(standing: true)[0]->scope)->toBe(DismissalScope::Url);
});

it('lists who dismissed what and why, and withdraws it', function (): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    mustBeDismissal('mccoy');
    actingAs(linkHealthSuperUser());

    $id = app(DismissalStore::class)->list(standing: true)[0]->id;

    get(linkHealthRoute('utilities.link-health.dismissals'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('uams::LinkHealthDismissals', false)
            ->where('list.total', 1)
            ->where('list.rows.0.id', $id)
            ->where('list.rows.0.by', 'Kirk')
            ->where('list.rows.0.reason', 'Known')
            ->where('list.rows.0.everywhere', false)
            ->has('list.rows.0.at')
            ->etc());

    post(linkHealthRoute('utilities.link-health.revoke'), ['id' => $id])->assertRedirect();

    expect(app(DismissalStore::class)->list(standing: true))->toBe([]);
});

it('keeps the dismissals of another site, and those for every site, from a site user', function (): void {
    linkHealthRun([
        'mccoy' => [ProbeOutcome::Broken],
        'spock' => [ProbeOutcome::Broken, 'site' => 'spock'],
    ]);
    mustBeDismissal('mccoy');
    mustBeDismissal('spock');
    app(DismissalStore::class)->dismiss(
        new LinkFinding(linkHealthKey('mccoy'), 'https://example.com/mccoy', ProbeOutcome::Broken->value),
        DismissalScope::Url,
        linkHealthSuperUser(),
    );
    actingAs(linkHealthSiteUser());

    get(linkHealthRoute('utilities.link-health.dismissals'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.total', 1)
            ->where('list.rows.0.place', linkHealthKey('mccoy'))
            ->etc());

    foreach (app(DismissalStore::class)->list(standing: true) as $dismissal) {
        if ($dismissal->occurrenceKey !== linkHealthKey('mccoy')) {
            post(linkHealthRoute('utilities.link-health.revoke'), ['id' => $dismissal->id], ['Accept' => 'application/json'])->assertNotFound();
        }
    }

    expect(app(DismissalStore::class)->list(standing: true))->toHaveCount(3);
});

it('queues a scan and returns, and opening the report queues none', function (): void {
    // The scan is unique: a lock an earlier test left would drop the first push (#2824)
    new UniqueLock(Cache::driver())->release(new ScanLinkHealth);
    Queue::fake();
    actingAs(linkHealthSuperUser());

    get(linkHealthRoute('utilities.link-health'))->assertOk();
    Queue::assertNothingPushed();

    // A second click while the first scan waits or runs adds nothing
    post(linkHealthRoute('utilities.link-health.scan'))->assertRedirect();
    post(linkHealthRoute('utilities.link-health.scan'))->assertRedirect();
    Queue::assertPushed(ScanLinkHealth::class, 1);
});

it('does not let a site user start a scan of every site', function (): void {
    Queue::fake();
    actingAs(linkHealthSiteUser());

    post(linkHealthRoute('utilities.link-health.scan'), [], ['Accept' => 'application/json'])->assertForbidden();
    Queue::assertNothingPushed();
});

it('covers the stored kinds under each classification', function (ReportKind $kind, array $stored): void {
    expect($kind->stored())->toBe($stored);
})->with([
    'external' => [ReportKind::External, ['external']],
    'first party' => [ReportKind::FirstPartyOther, ['first_party_other']],
    'internal' => [ReportKind::Internal, ['internal']],
    'reference' => [ReportKind::Reference, [LinkKind::EntryReference->value, LinkKind::TermReference->value, LinkKind::AssetReference->value]],
    'relation' => [ReportKind::Relation, [LinkKind::EntryRelation->value]],
]);

it('names a global set and links to it, on a site the set is on', function (): void {
    $set = mustBe(GlobalSetItem::class, GlobalSet::make('notices'), 'a global set');
    $set->title('Sickbay Notices');
    $set->sites(['kirk' => null]);
    $set->save();

    $linker = app(ReportItemLinker::class);
    $user = linkHealthSuperUser();
    actingAs($user);

    expect($linker->describe('global', 'notices', 'kirk', $user))
        ->toBe(['title' => 'Sickbay Notices', 'edit_url' => mustBe(Variables::class, $set->in('kirk'), 'the values')->editUrl()])
        ->and($linker->describe('global', 'notices', 'spock', $user))
        ->toBe(['title' => 'notices', 'edit_url' => null]);
});

it('names a term and links to it', function (): void {
    $taxonomy = mustBe(TaxonomyItem::class, Taxonomy::make('topics'), 'a taxonomy');
    $taxonomy->sites(['kirk']);
    $taxonomy->save();

    $term = mustBe(TermItem::class, Term::make(), 'a term');
    $term->taxonomy('topics');
    $term->slug('warp');
    $term->dataForLocale('kirk', ['title' => 'Warp Theory']);
    $term->save();

    $user = linkHealthSuperUser();
    actingAs($user);

    expect(app(ReportItemLinker::class)->describe('term', 'topics::warp', 'kirk', $user))
        ->toBe(['title' => 'Warp Theory', 'edit_url' => mustBe(LocalizedTerm::class, $term->in('kirk'), 'the term')->editUrl()]);
});

it('shows the stored id for an item that is not there', function (string $type, string $id): void {
    $user = linkHealthSuperUser();
    actingAs($user);

    expect(app(ReportItemLinker::class)->describe($type, $id, 'kirk', $user))
        ->toBe(['title' => $id, 'edit_url' => null]);
})->with([
    'an entry' => ['entry', 'nobody'],
    'a global set' => ['global', 'nothing'],
    'a term' => ['term', 'topics::nothing'],
    'a type it does not know' => ['asset', 'kirk'],
]);

it('shows the id of an entry whose title is empty, and still links to it', function (): void {
    $collection = mustBe(Collection::class, CollectionFacade::make('pages'), 'a collection');
    $collection->sites(['kirk']);
    $collection->save();

    $entry = mustBe(EntryItem::class, Entry::make(), 'an entry');
    $entry->collection('pages');
    $entry->id('scotty');
    $entry->slug('scotty');
    $entry->locale('kirk');
    $entry->data(['title' => '']);
    $entry->saveQuietly();

    $user = linkHealthSuperUser();
    actingAs($user);

    expect(app(ReportItemLinker::class)->describe('entry', 'scotty', 'kirk', $user))
        ->toBe(['title' => 'scotty', 'edit_url' => $entry->editUrl()]);
});

it('reads one page in whole numbers, and keeps the page number in range', function (): void {
    $report = app(LinkHealthReport::class);
    $empty = linkHealthRun([]);

    expect($report->page($empty, ['kirk'], new ReportFilters, 0))->toBe(['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1]);

    $links = [];

    foreach (range(1, LinkHealthReport::PER_PAGE + 1) as $number) {
        $links[sprintf('ensign-%02d', $number)] = [ProbeOutcome::Broken];
    }

    $run = linkHealthRun($links);
    $second = $report->page($run, ['kirk'], new ReportFilters, 2);

    expect([$second['total'], $second['page'], $second['pages'], count($second['rows'])])->toBe([26, 2, 2, 1])
        ->and($report->page($run, ['kirk'], new ReportFilters, 0)['page'])->toBe(1);
});

it('reads a column that holds nothing as empty text', function (): void {
    $run = linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    DB::table('link_health_occurrences')->update(['location' => null]);

    expect(app(LinkHealthReport::class)->page($run, ['kirk'], new ReportFilters, 1)['rows'][0]->location)->toBe('');
});

it('lists the items with the most broken links, with the count of each', function (): void {
    $run = linkHealthRun(['mccoy' => [ProbeOutcome::Broken], 'scotty' => [ProbeOutcome::Broken]]);

    expect(app(LinkHealthReport::class)->worst($run, ['kirk'], 5))->toBe([
        ['item_type' => 'entry', 'item_id' => 'mccoy', 'links' => 1],
        ['item_type' => 'entry', 'item_id' => 'scotty', 'links' => 1],
    ]);
});

it('looks up places in groups of five hundred, and keeps what each group finds', function (): void {
    $run = linkHealthRun(['scotty' => [ProbeOutcome::Broken], 'sulu' => [ProbeOutcome::Broken]]);
    $keys = [
        linkHealthKey('scotty'),
        ...array_map(static fn (int $number): string => linkHealthKey("ensign-{$number}"), range(1, 499)),
        linkHealthKey('sulu'),
    ];
    $bindings = [];
    DB::listen(function (QueryExecuted $query) use (&$bindings): void {
        $bindings[] = count($query->bindings);
    });

    expect(app(LinkHealthReport::class)->visibleKeys($run, ['kirk'], $keys))
        ->toBe([linkHealthKey('scotty'), linkHealthKey('sulu')])
        // The run, the site and the keys of each group
        ->and($bindings)->toBe([502, 3]);
});

/**
 * The properties the page was given.
 *
 * @param  array<string, mixed>  $query
 * @return array<array-key, mixed>
 */
function linkHealthProps(string $route, array $query = []): array
{
    $props = [];

    get(linkHealthRoute($route, $query))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = mustBeArray($page->toArray()['props'] ?? null, 'the properties');
        });

    return $props;
}

it('gives the page every part of a row', function (): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    mustBeDismissal('mccoy');
    actingAs(linkHealthSuperUser());

    $row = mustBeArray(data_get(linkHealthProps('utilities.link-health'), 'list.rows.0'), 'a row');

    expect(array_keys($row))->toBe([
        'id', 'value', 'outcome', 'status', 'final_url', 'cosmetic_redirect', 'reason', 'kind', 'site',
        'container', 'location', 'title', 'edit_url', 'newly_broken', 'dismissal',
    ])->and(array_keys(mustBeArray($row['dismissal'], 'a dismissal')))->toBe(['stands', 'by', 'at', 'reason']);
});

it('gives the dismissals page each dismissal, what may be done and where', function (): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    mustBeDismissal('mccoy');
    actingAs(linkHealthSuperUser());

    $dismissal = app(DismissalStore::class)->list(standing: true)[0];
    $props = linkHealthProps('utilities.link-health.dismissals');

    expect(data_get($props, 'list.rows.0'))->toBe([
        'id' => $dismissal->id,
        'everywhere' => false,
        'place' => linkHealthKey('mccoy'),
        'value' => 'https://example.com/mccoy',
        'outcome' => 'broken',
        'status' => $dismissal->status,
        'final_url' => $dismissal->finalUrl,
        'by' => 'Kirk',
        'at' => $dismissal->dismissedAt->toIso8601String(),
        'reason' => 'Known',
    ])
        ->and(array_keys(mustBeArray($props['list'] ?? null, 'the list')))->toBe(['rows', 'total', 'page', 'pages'])
        ->and($props['can'] ?? null)->toBe(['revoke' => true])
        ->and($props['urls'] ?? null)->toBe([
            'index' => linkHealthRoute('utilities.link-health.dismissals'),
            'report' => linkHealthRoute('utilities.link-health'),
            'revoke' => linkHealthRoute('utilities.link-health.revoke'),
        ]);
});

it('cuts the dismissals into pages, and lists all of them to a user of every site', function (): void {
    actingAs(linkHealthSuperUser());

    $shape = static function (?int $number = null): array {
        $list = mustBeArray(linkHealthProps('utilities.link-health.dismissals', $number === null ? [] : ['page' => $number])['list'] ?? null, 'the list');

        return [count(mustBeArray($list['rows'] ?? null, 'the rows')), $list['total'] ?? null, $list['page'] ?? null, $list['pages'] ?? null];
    };

    expect($shape())->toBe([0, 0, 1, 1]);

    // No scan has stored any of these places
    foreach (range(1, 26) as $number) {
        mustBeDismissal("ensign-{$number}");
    }

    expect($shape())->toBe([25, 26, 1, 2])
        ->and($shape(2))->toBe([1, 26, 2, 2])
        ->and($shape(99))->toBe([1, 26, 2, 2])
        ->and($shape(0))->toBe([25, 26, 1, 2]);
});

it('says what is wrong with a dismissal it cannot read', function (array $input, string $field): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    actingAs(linkHealthSuperUser());

    /** @var array<string, mixed> $input */
    post(linkHealthRoute('utilities.link-health.dismiss'), $input, ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);

    expect(app(DismissalStore::class)->list())->toBe([]);
})->with([
    'no row' => [['scope' => 'occurrence'], 'id'],
    'a row that is no number' => [['id' => 'warp', 'scope' => 'occurrence'], 'id'],
    'no scope' => [['id' => 1], 'scope'],
    'a scope it does not know' => [['id' => 1, 'scope' => 'galaxy'], 'scope'],
    'a reason that is no text' => [['id' => 1, 'scope' => 'occurrence', 'reason' => ['warp']], 'reason'],
    'a reason that is too long' => [['id' => 1, 'scope' => 'occurrence', 'reason' => str_repeat('w', 1001)], 'reason'],
]);

it('takes a dismissal with no reason, and says it was made', function (): void {
    linkHealthRun(['mccoy' => [ProbeOutcome::Broken]]);
    actingAs(linkHealthSuperUser());

    post(linkHealthRoute('utilities.link-health.dismiss'), ['id' => linkHealthRowId('mccoy'), 'scope' => 'occurrence', 'reason' => null])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $toasts = Toast::toArray();

    expect(app(DismissalStore::class)->list(standing: true))->toHaveCount(1)
        ->and(data_get($toasts, '0.type'))->toBe('success')
        ->and(data_get($toasts, '0.message'))->toContain('Link dismissed');
});

it('says what is wrong with a withdrawal it cannot read', function (array $input): void {
    actingAs(linkHealthSuperUser());

    /** @var array<string, mixed> $input */
    post(linkHealthRoute('utilities.link-health.revoke'), $input, ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('id');
})->with(['nothing named' => [[]], 'no number' => [['id' => 'warp']]]);

it('says that a dismissal was withdrawn', function (): void {
    mustBeDismissal('mccoy');
    actingAs(linkHealthSuperUser());

    post(linkHealthRoute('utilities.link-health.revoke'), ['id' => app(DismissalStore::class)->list(standing: true)[0]->id])
        ->assertRedirect();

    $toasts = Toast::toArray();

    expect(data_get($toasts, '0.type'))->toBe('success')
        ->and(data_get($toasts, '0.message'))->toContain('Dismissal withdrawn');
});
