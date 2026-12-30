<?php

declare(strict_types=1);

use App\Services\LinkHealth\ContentItemType;
use App\Services\LinkHealth\Dismissals\DismissalScope;
use App\Services\LinkHealth\Dismissals\FindingDismissal;
use App\Services\LinkHealth\Dismissals\LinkDismissal;
use App\Services\LinkHealth\LinkKind;
use App\Services\LinkHealth\LinkOccurrence;
use App\Services\LinkHealth\LinkTarget;
use App\Services\LinkHealth\ProbeOutcome;
use App\Services\LinkHealth\RedirectChange;
use App\Services\LinkHealth\RunStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Coverage for {@see RunStore} — persisting runs so consecutive ones can be diffed (UAMS-Web/uams-statamic-archive#1766).
 *
 * @command  php artisan test --compact tests/Feature/Services/LinkHealth/RunStoreTest.php
 */
uses(TestCase::class, RefreshDatabase::class);

covers(RunStore::class);

/**
 * Mark a stored run finished, as the scan does once it has compared it.
 */
function finishedLinkRun(RunStore $store, int $runId): int
{
    $store->complete($runId, [], []);

    return $runId;
}

it('stamps a run with its creation timestamps', function (): void {
    $store = new RunStore;

    $runId = $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]);

    // Read column-wise rather than through `first()`, whose `stdClass|null` return makes every
    // property access a larastan level-10 error.
    $run = DB::table('link_health_runs')->where('id', $runId);

    expect($run->value('created_at'))->not->toBeNull()
        ->and($run->value('updated_at'))->not->toBeNull();
});

it('stores an empty value for an occurrence that carries none', function (): void {
    $store = new RunStore;

    // The outcome has no matching entry in the values map, so the default is what lands.
    $runId = $store->record(['entry:a:body.0' => ProbeOutcome::Broken], []);

    $value = DB::table('link_health_occurrences')
        ->where('run_id', $runId)
        ->where('occurrence_key', 'entry:a:body.0')
        ->value('value');

    expect($value)->toBe('');
});

it('reads back the outcomes of the previous run', function (): void {
    $store = new RunStore;

    $first = finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]));
    $second = $store->record(['entry:a:body.0' => ProbeOutcome::Broken]);

    expect($store->previousOutcomes($second))->toBe(['entry:a:body.0' => 'healthy'])
        ->and($first)->toBeLessThan($second);
});

it('passes over runs that never finished, however many they are', function (?string $entry, int $died): void {
    $store = new RunStore;
    $scan = static fn (ProbeOutcome $outcome): int => $store->record(['entry:a:body.0' => $outcome], entry: $entry);

    $older = finishedLinkRun($store, $scan(ProbeOutcome::Broken));
    finishedLinkRun($store, $scan(ProbeOutcome::Healthy));

    // Each of these died after storing the break, so nobody was told of it
    for ($i = 0; $i < $died; $i++) {
        $scan(ProbeOutcome::Broken);
    }

    // Only the newest finished run outlives the bound
    expect($store->previousOutcomes($scan(ProbeOutcome::Broken), entry: $entry))->toBe(['entry:a:body.0' => 'healthy'])
        ->and(DB::table('link_health_runs')->where('id', $older)->exists())->toBeFalse();
})->with([
    'every site' => [null, RunStore::RETAINED_RUNS],
    'one entry' => ['a', RunStore::RETAINED_ENTRY_RUNS],
]);

it('returns nothing when there is no earlier run', function (): void {
    $store = new RunStore;
    $only = $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]);

    // Not an error state: the first scan has nothing to diff against, and the diff treats an
    // absent record as newly SEEN rather than newly broken.
    expect($store->previousOutcomes($only))->toBe([]);
});

// This is a correctness requirement rather than a refinement. A `--site` run diffed against a
// full one would show every occurrence outside that site as absent; the next full run would then
// read hundreds of links as newly broken. That number looks like news and is an artifact.
it('never diffs a scoped run against a differently scoped one', function (): void {
    $store = new RunStore;

    finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Healthy], [], null, null));
    $scoped = $store->record(['entry:b:body.0' => ProbeOutcome::Broken], [], 'health', null);

    // The full run is not this scoped run's predecessor.
    expect($store->previousOutcomes($scoped, 'health'))->toBe([]);
});

it('separates two runs that differ only by collection scope', function (): void {
    $store = new RunStore;

    // Same site, different collections: neither is the other's predecessor.
    finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Healthy], [], 'health', 'pages'));
    $posts = $store->record(['entry:b:body.0' => ProbeOutcome::Broken], [], 'health', 'posts');

    expect($store->previousOutcomes($posts, 'health', 'posts'))->toBe([]);

    // And a matching collection scope does find its own predecessor.
    $pages = $store->record(['entry:a:body.0' => ProbeOutcome::Broken], [], 'health', 'pages');

    expect($store->previousOutcomes($pages, 'health', 'pages'))->toBe(['entry:a:body.0' => 'healthy']);
});

it('finds the previous run with a matching scope', function (): void {
    $store = new RunStore;

    finishedLinkRun($store, $store->record(['entry:b:body.0' => ProbeOutcome::Healthy], [], 'health', null));
    finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Healthy], [], null, null));
    $second = $store->record(['entry:b:body.0' => ProbeOutcome::Broken], [], 'health', null);

    // Skips the intervening full run rather than taking the most recent by id.
    expect($store->previousOutcomes($second, 'health'))->toBe(['entry:b:body.0' => 'healthy']);
});

it('stores the value alongside the outcome', function (): void {
    $store = new RunStore;
    $run = $store->record(
        ['entry:a:body.0' => ProbeOutcome::Broken],
        ['entry:a:body.0' => 'https://example.com/gone'],
    );

    expect(DB::table('link_health_occurrences')->where('run_id', $run)->value('value'))
        ->toBe('https://example.com/gone');
});

it('retains the ten most recent runs', function (): void {
    $store = new RunStore;

    // A literal count, not the constant: an expectation read from RETAINED_RUNS moves with it
    // and could not notice the limit changing
    $ids = [];

    for ($i = 0; $i < 14; $i++) {
        $ids[] = $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]);
    }

    expect($store->runCount())->toBe(10)
        ->and(DB::table('link_health_runs')->orderBy('id')->pluck('id')->all())->toBe(array_slice($ids, 4));
});

// A bounded table that leaves orphaned children is not bounded. The cascade is what makes the
// retention real rather than nominal.
it('drops a pruned run occurrences with it', function (): void {
    $store = new RunStore;

    $first = $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]);

    for ($i = 0; $i < RunStore::RETAINED_RUNS + 2; $i++) {
        $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]);
    }

    expect(DB::table('link_health_occurrences')->where('run_id', $first)->count())->toBe(0);
});

// #2215: every on-publish scan records a run scoped to its site and collection. Pruned across
// all scopes, eleven of them pushed the last full run out, and the next full run then had
// nothing to diff against, so it could not say which links were newly broken.
it('keeps the last full run when more than ten one-entry runs follow it', function (): void {
    $store = new RunStore;

    $full = finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]));

    for ($i = 0; $i < 11; $i++) {
        $store->record(['entry:b:body.0' => ProbeOutcome::Healthy], site: 'default', collection: 'pages');
    }

    $next = $store->record(['entry:a:body.0' => ProbeOutcome::Broken]);

    expect(DB::table('link_health_runs')->where('id', $full)->exists())->toBeTrue()
        ->and($store->previousOutcomes($next))->toBe(['entry:a:body.0' => 'healthy']);
});

it('bounds each scope to the ten most recent runs of that scope', function (): void {
    $store = new RunStore;

    $full = [];
    $scoped = [];

    for ($i = 0; $i < 12; $i++) {
        $full[] = $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]);
        $scoped[] = $store->record(['entry:b:body.0' => ProbeOutcome::Healthy], site: 'default', collection: 'pages');
    }

    $kept = static fn (?string $site, ?string $collection): array => DB::table('link_health_runs')
        ->where('scope_site', $site)
        ->where('scope_collection', $collection)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($store->runCount())->toBe(20)
        ->and($kept(null, null))->toBe(array_slice($full, 2))
        ->and($kept('default', 'pages'))->toBe(array_slice($scoped, 2));
});

it('stores the reason a target was not reached, and null where there is none', function (): void {
    // UAMS-Web/uams-statamic-archive#1768. An `unverifiable` outcome does not say whether the guard refused the host or it never
    // answered; the stored reason does, for a report that reads the run later.
    $store = new RunStore;

    $runId = $store->record(
        [
            'entry:a:body.0' => ProbeOutcome::Unverifiable,
            'entry:a:body.1' => ProbeOutcome::Healthy,
        ],
        [],
        null,
        null,
        ['entry:a:body.0' => 'cURL error 6: Could not resolve host: inside.uams.edu'],
    );

    $reasons = DB::table('link_health_occurrences')
        ->where('run_id', $runId)
        ->pluck('reason', 'occurrence_key')
        ->all();

    expect($reasons)->toBe([
        'entry:a:body.0' => 'cURL error 6: Could not resolve host: inside.uams.edu',
        'entry:a:body.1' => null,
    ]);
});

// #2368: a one-entry run carries its entry in its scope. Without it, publishing entry B between
// two publishes of entry A made A's baseline B's run.
it('diffs a one-entry run only against the previous run of the same entry', function (): void {
    $store = new RunStore;

    finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Healthy], site: 'default', collection: 'pages', entry: 'a'));
    finishedLinkRun($store, $store->record(['entry:b:body.0' => ProbeOutcome::Healthy], site: 'default', collection: 'pages', entry: 'b'));
    $next = $store->record(['entry:a:body.0' => ProbeOutcome::Broken], site: 'default', collection: 'pages', entry: 'a');

    expect($store->previousOutcomes($next, 'default', 'pages', 'a'))->toBe(['entry:a:body.0' => 'healthy']);
});

it('never diffs a site and collection run against a one-entry run', function (): void {
    $store = new RunStore;

    finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Healthy], site: 'default', collection: 'pages'));
    finishedLinkRun($store, $store->record(['entry:b:body.0' => ProbeOutcome::Healthy], site: 'default', collection: 'pages', entry: 'b'));
    $next = $store->record(['entry:a:body.0' => ProbeOutcome::Broken], site: 'default', collection: 'pages');

    expect($store->previousOutcomes($next, 'default', 'pages'))->toBe(['entry:a:body.0' => 'healthy']);
});

it('keeps the two most recent runs of each entry and leaves other scopes alone', function (): void {
    $store = new RunStore;

    $collection = [];
    $first = [];
    $second = [];

    for ($i = 0; $i < 3; $i++) {
        $collection[] = $store->record(['entry:a:body.0' => ProbeOutcome::Healthy], site: 'default', collection: 'pages');
        $first[] = $store->record(['entry:a:body.0' => ProbeOutcome::Healthy], site: 'default', collection: 'pages', entry: 'a');
        $second[] = $store->record(['entry:b:body.0' => ProbeOutcome::Healthy], site: 'default', collection: 'pages', entry: 'b');
    }

    $kept = static fn (?string $entry): array => DB::table('link_health_runs')
        ->where('scope_entry', $entry)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($kept('a'))->toBe(array_slice($first, 1))
        ->and($kept('b'))->toBe(array_slice($second, 1))
        ->and($kept(null))->toBe($collection);
});

it('stores where each link ended, and nulls where there is nothing to say', function (): void {
    $runId = (new RunStore)->record(
        [
            'entry:a:moved' => ProbeOutcome::Redirected,
            'entry:a:direct' => ProbeOutcome::Healthy,
            'entry:a:silent' => ProbeOutcome::Unreachable,
        ],
        targets: [
            'entry:a:moved' => new LinkTarget(200, 'https://example.com/new', 3, RedirectChange::Substantive),
            'entry:a:direct' => new LinkTarget(204),
        ],
    );

    $stored = static fn (string $column): array => DB::table('link_health_occurrences')
        ->where('run_id', $runId)
        ->orderBy('id')
        ->pluck($column, 'occurrence_key')
        ->all();

    expect($stored('status'))->toBe(['entry:a:moved' => 200, 'entry:a:direct' => 204, 'entry:a:silent' => null])
        ->and($stored('final_url'))->toBe(['entry:a:moved' => 'https://example.com/new', 'entry:a:direct' => null, 'entry:a:silent' => null])
        ->and($stored('redirect_hops'))->toBe(['entry:a:moved' => 3, 'entry:a:direct' => null, 'entry:a:silent' => null])
        ->and($stored('redirect_change'))->toBe(['entry:a:moved' => 'substantive', 'entry:a:direct' => null, 'entry:a:silent' => null]);
});

// --- #174: what the report filters and pages by ------------------------------------------------------

it('stores where each link is and what kind it is, and nulls where that was not given', function (): void {
    $occurrence = new LinkOccurrence(
        ContentItemType::Term,
        'topics',
        'topics::warp-drive',
        'health',
        'page_builder',
        [2, 'cta', 'url'],
        'https://example.com',
        LinkKind::External,
        false,
    );

    $runId = (new RunStore)->record(
        ['with' => ProbeOutcome::Broken, 'without' => ProbeOutcome::Broken],
        occurrences: ['with' => $occurrence],
    );

    $columns = ['item_type', 'container', 'item_id', 'site', 'location', 'kind'];
    $rows = DB::table('link_health_occurrences')->where('run_id', $runId)->orderBy('id')->get($columns)->map(fn (object $row): array => (array) $row)->all();

    expect($rows)->toBe([
        [
            'item_type' => 'term',
            'container' => 'topics',
            'item_id' => 'topics::warp-drive',
            'site' => 'health',
            'location' => 'page_builder.2.cta.url',
            'kind' => 'external',
        ],
        array_fill_keys($columns, null),
    ]);
});

it('never diffs a run that checked external links against one that skipped them', function (): void {
    $store = new RunStore;

    finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Broken]));
    finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Refused], skippedExternal: true));
    $full = $store->record(['entry:a:body.0' => ProbeOutcome::Broken]);
    $skipping = $store->record(['entry:a:body.0' => ProbeOutcome::Refused], skippedExternal: true);

    expect($store->previousOutcomes($full))->toBe(['entry:a:body.0' => 'broken'])
        ->and($store->previousOutcomes($skipping, skippedExternal: true))->toBe(['entry:a:body.0' => 'refused']);
});

it('keeps the last full run however many runs that skipped external links follow it', function (): void {
    $store = new RunStore;
    $full = $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]);

    for ($i = 0; $i <= RunStore::RETAINED_RUNS; $i++) {
        $store->record(['entry:a:body.0' => ProbeOutcome::Refused], skippedExternal: true);
    }

    expect(DB::table('link_health_runs')->where('id', $full)->exists())->toBeTrue()
        ->and(DB::table('link_health_runs')->where('skipped_external', true)->count())->toBe(RunStore::RETAINED_RUNS);
});

it('marks the newly broken and the dismissed links of one run, and the run as finished', function (): void {
    $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
    $store = new RunStore;
    $outcomes = array_fill_keys(['broke', 'hidden', 'also-hidden', 'changed', 'plain'], ProbeOutcome::Broken);
    $earlier = $store->record($outcomes);
    $runId = $store->record($outcomes);

    $dismissal = static fn (int $id): LinkDismissal => new LinkDismissal(
        $id,
        DismissalScope::Url,
        null,
        'https://example.com',
        'broken',
        404,
        null,
        'uhura',
        'Nyota Uhura',
        Carbon::now(),
        null,
        null,
        null,
        null,
        null,
    );

    $store->complete($runId, ['broke'], [
        'hidden' => new FindingDismissal($dismissal(7), true),
        'also-hidden' => new FindingDismissal($dismissal(7), true),
        'changed' => new FindingDismissal($dismissal(8), false),
    ]);

    $marks = static fn (int $id): array => DB::table('link_health_occurrences')
        ->where('run_id', $id)
        ->orderBy('id')
        ->get(['occurrence_key', 'newly_broken', 'dismissal_id', 'dismissed'])
        ->map(fn (object $row): array => array_values((array) $row))
        ->all();

    expect($marks($runId))->toEqual([
        ['broke', 1, null, 0],
        ['hidden', 0, 7, 1],
        ['also-hidden', 0, 7, 1],
        ['changed', 0, 8, 0],
        ['plain', 0, null, 0],
    ])->and($marks($earlier))->toEqual(array_map(static fn (string $key): array => [$key, 0, null, 0], array_keys($outcomes)));

    expect(DB::table('link_health_runs')->where('id', $runId)->value('completed_at'))->toBe('2026-12-01 12:00:00')
        ->and(DB::table('link_health_runs')->where('id', $earlier)->value('completed_at'))->toBeNull();
});

it('keeps the runs that looked for sections apart from the ones that did not (#176)', function (): void {
    $store = new RunStore;

    finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::MissingAnchor], anchors: true));

    for ($i = 0; $i < RunStore::RETAINED_RUNS; $i++) {
        finishedLinkRun($store, $store->record(['entry:a:body.0' => ProbeOutcome::Healthy]));
    }

    $next = $store->record(['entry:a:body.0' => ProbeOutcome::MissingAnchor], anchors: true);

    expect($store->previousOutcomes($next, anchors: true))->toBe(['entry:a:body.0' => 'missing_anchor'])
        ->and($store->previousOutcomes($next))->toBe(['entry:a:body.0' => 'healthy'])
        ->and(DB::table('link_health_runs')->where('scope_anchors', true)->count())->toBe(2)
        ->and(DB::table('link_health_runs')->where('scope_anchors', false)->count())->toBe(RunStore::RETAINED_RUNS);
});
