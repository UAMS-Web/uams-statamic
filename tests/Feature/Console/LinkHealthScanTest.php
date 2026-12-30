<?php

declare(strict_types=1);

use App\Console\Commands\LinkHealthScan;
use App\Services\LinkHealth\Dismissals\DismissalScope;
use App\Services\LinkHealth\Dismissals\DismissalStore;
use App\Services\LinkHealth\Dismissals\LinkDismissal;
use App\Services\LinkHealth\Dismissals\LinkFinding;
use App\Services\LinkHealth\HostThrottle;
use App\Services\LinkHealth\ProbeOutcome;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Statamic\Auth\File\User as FileUser;
use Statamic\Entries\Collection;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Globals\Variables;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\StacheIsolatedTestCase;
use Tests\Support\ThrowawayRoot;
use UAMSWeb\Aether\Shared\Http\OutboundUrlGuard;

/**
 * Coverage for `link-health:scan` — the console entry point (UAMS-Web/uams-statamic-archive#1766).
 *
 * Runs with `--skip-external` unless a case is specifically about probing, so the command's own
 * behavior is tested without the network being a variable in it.
 *
 * @command  php artisan test --compact tests/Feature/Console/LinkHealthScanTest.php
 */
uses(StacheIsolatedTestCase::class, RefreshDatabase::class);

covers(LinkHealthScan::class);

const LHS_COLLECTION = 'lhs_pages';

/**
 * @param  array<string, mixed>  $data
 */
function lhsMakeEntry(string $id, array $data): void
{
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->collection(LHS_COLLECTION);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->id($id);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->slug($id);
    /** @var Statamic\Entries\Entry $entry */
    $entry = $entry->data($data);
    $entry->saveQuietly();
}

beforeEach(function (): void {
    /** @var Collection $collection */
    $collection = CollectionFacade::make(LHS_COLLECTION);
    /** @var Collection $collection */
    $collection = $collection->title('LHS Pages');
    /** @var Collection $collection */
    $collection = $collection->routes('/lhs/{slug}');
    $collection->save();

    /** @var Blueprint $blueprint */
    $blueprint = Statamic\Facades\Blueprint::make('lhs_page');
    /** @var Blueprint $blueprint */
    $blueprint = $blueprint->setNamespace('collections.'.LHS_COLLECTION);
    /** @var Blueprint $blueprint */
    $blueprint = $blueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
        ['handle' => 'cta_url', 'field' => ['type' => 'text']],
        ['handle' => 'related', 'field' => ['type' => 'entries']],
    ]]]]]]);
    $blueprint->save();
});

it('runs, reports a summary, and persists the run', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/nowhere']);

    pendingArtisan('link-health:scan', ['--skip-external' => true])
        ->expectsOutputToContain('Occurrences:')
        ->expectsOutputToContain('Newly broken:')
        ->assertExitCode(0);

    expect(DB::table('link_health_runs')->count())->toBe(1);
});

// A scan that finds broken links has done its job. Exiting non-zero would make every scheduled
// run look like a tooling failure and train whoever reads it to ignore the signal.
it('exits zero even when it finds broken links', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/definitely-missing']);

    pendingArtisan('link-health:scan', ['--skip-external' => true])->assertExitCode(0);
});

it('reports nothing as newly broken on the first run', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/missing']);

    // Nothing to diff against, and an occurrence with no previous record is newly SEEN.
    pendingArtisan('link-health:scan', ['--skip-external' => true])
        ->expectsOutputToContain('Newly broken:  0')
        ->assertExitCode(0);
});

it('reports a link that broke between two runs', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/lhs-target']);
    lhsMakeEntry('lhs-target', ['cta_url' => '/lhs/lhs-a']);

    // First run: the target exists, so the link is healthy.
    pendingArtisan('link-health:scan', ['--skip-external' => true])->assertExitCode(0);

    // Remove the target, then scan again.
    /** @var Statamic\Entries\Entry|null $target */
    $target = Entry::find('lhs-target');
    $target?->delete();

    pendingArtisan('link-health:scan', ['--skip-external' => true])
        ->expectsOutputToContain('Newly broken:  1')
        ->assertExitCode(0);
});

it('scopes the WORK by collection, not just the report', function (): void {
    /** @var Collection $other */
    $other = CollectionFacade::make('lhs_other');
    /** @var Collection $other */
    $other = $other->title('LHS Other');
    $other->save();

    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/x']);

    /** @var Statamic\Entries\Entry $outside */
    $outside = Entry::make();
    /** @var Statamic\Entries\Entry $outside */
    $outside = $outside->collection('lhs_other');
    /** @var Statamic\Entries\Entry $outside */
    $outside = $outside->id('lhs-out');
    /** @var Statamic\Entries\Entry $outside */
    $outside = $outside->slug('out');
    $outside->saveQuietly();

    // The entry count is printed, so the scope is visible as work rather than inferred.
    pendingArtisan('link-health:scan', ['--collection' => LHS_COLLECTION, '--skip-external' => true])
        ->expectsOutputToContain('across 1 entry')
        ->assertExitCode(0);
});

it('issues no outbound request under --skip-external', function (): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => ['93.184.216.34']);
    Http::fake();

    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/external']);

    pendingArtisan('link-health:scan', ['--skip-external' => true])->assertExitCode(0);

    Http::assertNothingSent();

    OutboundUrlGuard::setResolver(null);
});

// --- UAMS-Web/uams-statamic-archive#1768: configured intranet hosts ---------------------------------------------------------

it('reports an unreachable intranet link as unverifiable with its reason, never as broken', function (): void {
    config(['link_health.intranet_hosts' => ['inside.uams.edu']]);
    OutboundUrlGuard::setResolver(fn (string $host): array => []);
    Http::fake(['*' => Http::failedConnection('cURL error 6: Could not resolve host: inside.uams.edu')]);

    lhsMakeEntry('lhs-a', ['cta_url' => 'https://inside.uams.edu/policies']);

    pendingArtisan('link-health:scan')
        ->expectsOutputToContain('Broken:        0')
        ->expectsOutputToContain('Refused:       0')
        ->expectsOutputToContain('Unverifiable:  1')
        ->expectsOutputToContain('Newly broken:  0')
        ->expectsOutputToContain('could not be reached from where the link checker ran')
        ->expectsOutputToContain('https://inside.uams.edu/policies — cURL error 6: Could not resolve host')
        ->assertExitCode(0);

    // The reason is stored with the run, because the printed report is discarded in production.
    $row = DB::table('link_health_occurrences')->first();

    expect($row->outcome ?? null)->toBe('unverifiable')
        ->and($row->reason ?? null)->toBeString()->toStartWith('cURL error 6: Could not resolve host');

    OutboundUrlGuard::setResolver(null);
});

it('checks a reachable intranet link and reports its real failure as broken', function (): void {
    config(['link_health.intranet_hosts' => ['inside.uams.edu']]);
    OutboundUrlGuard::setResolver(fn (string $host): array => ['10.1.2.3']);
    Http::fake(['*' => Http::response('', 404)]);

    lhsMakeEntry('lhs-a', ['cta_url' => 'https://inside.uams.edu/gone']);

    pendingArtisan('link-health:scan')
        ->expectsOutputToContain('Broken:        1')
        ->expectsOutputToContain('Unverifiable:  0')
        ->assertExitCode(0);

    expect(DB::table('link_health_occurrences')->pluck('outcome')->all())->toBe(['broken'])
        ->and(DB::table('link_health_occurrences')->value('reason'))->toBeNull();

    OutboundUrlGuard::setResolver(null);
});

it('counts a guard refusal apart from broken and unverifiable', function (): void {
    config(['link_health.intranet_hosts' => ['inside.uams.edu']]);
    OutboundUrlGuard::setResolver(fn (string $host): array => ['10.0.0.9']);
    Http::fake(['*' => Http::response('', 200)]);

    lhsMakeEntry('lhs-a', ['cta_url' => 'https://payroll.internal/admin']);

    pendingArtisan('link-health:scan')
        ->expectsOutputToContain('Broken:        0')
        ->expectsOutputToContain('Refused:       1')
        ->expectsOutputToContain('Unverifiable:  0')
        ->assertExitCode(0);

    Http::assertNothingSent();

    // A refusal is told apart from a connection failure by its stored reason, not only by the
    // outcome.
    expect(DB::table('link_health_occurrences')->value('reason'))
        ->toBeString()
        ->toStartWith('Refusing host that resolves to a non-public address: payroll.internal');

    OutboundUrlGuard::setResolver(null);
});

// --- #964: the report's exact shape ----------------------------------------------------------------
//
// The cases above assert counts. These pin what an operator reads line by line: the progress
// preamble, the key each newly broken link is listed by, the twenty-line caps, and which outcomes
// count as broken. Each one asserts the printed text through Artisan::output(), which is read once
// because it drains its buffer.

/**
 * Run `link-health:scan` and return everything it printed.
 *
 * @param  array<string, mixed>  $options
 */
function lhsScanOutput(array $options = []): string
{
    Artisan::call('link-health:scan', $options);

    // The console writes PHP_EOL, which is "\r\n" on Windows; the assertions use "\n"
    return str_replace("\r\n", "\n", Artisan::output());
}

/**
 * The lines the report lists under "Newly broken", each an occurrence key.
 *
 * @return list<string>
 */
function lhsListedKeys(string $output): array
{
    preg_match_all('/^  (entry:[^\n]+)$/m', $output, $matches);

    return $matches[1];
}

it('announces the collection step, advances once per occurrence, and leaves a blank line before the summary', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/nowhere']);
    lhsMakeEntry('lhs-b', ['cta_url' => '/lhs/elsewhere']);

    $output = lhsScanOutput(['--skip-external' => true]);

    // The first advance always draws: the bar has never written, so its redraw interval is
    // already past. The step it draws is the evidence each occurrence advanced the bar.
    expect($output)->toStartWith("Collecting link occurrences...\n")
        ->and($output)->toContain(' 1/2 [')
        ->and($output)->toContain(' 2/2 [')
        ->and($output)->toContain("] 100%\n\nOccurrences:   2\n");
});

it('lists a newly broken link by its full occurrence key', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/lhs-target']);
    lhsMakeEntry('lhs-target', ['cta_url' => '/lhs/lhs-a']);

    lhsScanOutput(['--skip-external' => true]);

    /** @var Statamic\Entries\Entry|null $target */
    $target = Entry::find('lhs-target');
    $target?->delete();

    // Item type, collection, id, site and field: two occurrences differing in any one of them are
    // separate histories, so the listed key names all five.
    expect(lhsScanOutput(['--skip-external' => true]))
        ->toContain("Newly broken:  1\n  entry:".LHS_COLLECTION.":lhs-a:default:cta_url\n");
});

it('lists at most the first twenty newly broken links', function (): void {
    lhsMakeEntry('lhs-target', ['cta_url' => '/lhs/lhs-target']);

    foreach (range(1, 21) as $n) {
        lhsMakeEntry(sprintf('lhs-%02d', $n), ['cta_url' => '/lhs/lhs-target']);
    }

    lhsScanOutput(['--skip-external' => true]);

    /** @var Statamic\Entries\Entry|null $target */
    $target = Entry::find('lhs-target');
    $target?->delete();

    $output = lhsScanOutput(['--skip-external' => true]);

    expect($output)->toContain('Newly broken:  21')
        ->and(lhsListedKeys($output))->toHaveCount(20);
});

it('counts a link as broken when its target resolves as missing, unpublished or a missing file', function (string $value): void {
    // An unpublished target: the reference resolves, the entry is not live.
    /** @var Statamic\Entries\Entry $draft */
    $draft = Entry::make();
    /** @var Statamic\Entries\Entry $draft */
    $draft = $draft->collection(LHS_COLLECTION);
    /** @var Statamic\Entries\Entry $draft */
    $draft = $draft->id('lhs-draft');
    /** @var Statamic\Entries\Entry $draft */
    $draft = $draft->slug('lhs-draft');
    /** @var Statamic\Entries\Entry $draft */
    $draft = $draft->published(false);
    $draft->saveQuietly();

    // A missing file: the asset record survives, the file under it does not.
    $root = storage_path('framework/testing/lhs_assets/'.ThrowawayRoot::segment());
    config(['filesystems.disks.lhs_assets' => ['driver' => 'local', 'root' => $root, 'url' => '/lhs-assets', 'visibility' => 'public']]);
    File::ensureDirectoryExists($root);
    File::put($root.'/gone.pdf', '%PDF-1.4 probe');

    /** @var Statamic\Assets\AssetContainer $container */
    $container = AssetContainer::make('lhs_files');
    $container->disk('lhs_assets');
    $container->title('LHS Files');
    $container->save();
    $container->makeAsset('gone.pdf')->save();
    File::delete($root.'/gone.pdf');

    lhsMakeEntry('lhs-a', ['cta_url' => $value]);

    expect(lhsScanOutput(['--skip-external' => true]))->toContain('Broken:        1');
})->with([
    'a missing entry' => 'entry::lhs-no-such-entry',
    'an unpublished entry' => 'entry::lhs-draft',
    'a missing file' => 'asset::lhs_files::gone.pdf',
]);

it('reserves a throttle slot for each external link it probes', function (): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => ['93.184.216.34']);
    Http::fake(['*' => Http::response('', 200)]);

    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/reserved']);

    // The reservation is a hit with a one-second decay, so reading attempts() after the scan
    // races that window on a slow runner; the limiter records each hit() call instead
    $limiter = new class(Cache::store()) extends RateLimiter
    {
        /** @var list<array{0: string, 1: DateInterval|DateTimeInterface|int}> */
        public array $hits = [];

        public function hit($key, $decaySeconds = 60)
        {
            $this->hits[] = [$key, $decaySeconds];

            return parent::hit($key, $decaySeconds);
        }
    };
    app()->instance(RateLimiter::class, $limiter);
    $key = HostThrottle::keyFor('https://example.com/reserved');

    try {
        $output = lhsScanOutput();

        expect($limiter->hits)->toBe([[$key, 1]])
            ->and($output)->toContain('Probed:        1 unique external URL(s)');
    } finally {
        $limiter->clear($key);
        OutboundUrlGuard::setResolver(null);
    }
});

it('reports an external link that broke between two runs', function (): void {
    // The first run stores `ok` as the previous outcome. Reading it back must recognize it as a
    // probe outcome, or the second run has no baseline and the break is reported as new-seen.
    OutboundUrlGuard::setResolver(fn (string $host): array => ['93.184.216.34']);
    $status = 200;
    Http::fake(function () use (&$status) {
        return Http::response('', $status);
    });

    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/flaky']);

    try {
        expect(lhsScanOutput())->toContain('Newly broken:  0');

        $status = 404;

        expect(lhsScanOutput())->toContain('Newly broken:  1');
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});

/**
 * Treat every given intranet host as unreachable, so each link to one is unverifiable.
 *
 * @param  list<string>  $hosts
 */
function lhsUnreachableIntranet(array $hosts): void
{
    config(['link_health.intranet_hosts' => $hosts]);
    OutboundUrlGuard::setResolver(fn (string $host): array => []);
    Http::fake(['*' => Http::failedConnection('cURL error 6: Could not resolve host')]);
}

/**
 * The URLs the report lists under the unverifiable explanation.
 *
 * @return list<string>
 */
function lhsListedUnverifiable(string $output): array
{
    preg_match_all('/^  (https:\/\/\S+) /m', $output, $matches);

    return $matches[1];
}

it('lists an unverifiable URL once however many links share it, after a blank line', function (): void {
    lhsUnreachableIntranet(['inside.uams.edu']);

    // The same URL from two entries is two occurrences and one listed URL.
    lhsMakeEntry('lhs-dup-1', ['cta_url' => 'https://inside.uams.edu/same']);
    lhsMakeEntry('lhs-dup-2', ['cta_url' => 'https://inside.uams.edu/same']);

    try {
        $output = lhsScanOutput();

        expect($output)->toContain('Unverifiable:  2')
            ->and($output)->toContain("Newly broken:  0\n\n".ProbeOutcome::Unverifiable->explanation()."\n")
            ->and(lhsListedUnverifiable($output))->toBe(['https://inside.uams.edu/same']);
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});

it('lists at most the first twenty unverifiable URLs', function (): void {
    $hosts = array_map(static fn (int $n): string => sprintf('inside%02d.uams.edu', $n), range(1, 21));
    lhsUnreachableIntranet($hosts);

    foreach ($hosts as $n => $host) {
        lhsMakeEntry(sprintf('lhs-u%02d', $n), ['cta_url' => 'https://'.$host.'/page']);
    }

    try {
        $output = lhsScanOutput();

        expect($output)->toContain('Unverifiable:  21')
            ->and(lhsListedUnverifiable($output))->toHaveCount(20);
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});

it('treats an empty --collection as no scope at all', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/x']);
    lhsMakeEntry('lhs-b', ['cta_url' => '/lhs/y']);

    expect(lhsScanOutput(['--collection' => '', '--skip-external' => true]))
        ->toContain('across 2 entries');
});

// A one-entry scan reads entry ids from the Stache's key index instead of hydrating every entry
// (UAMS-Web/uams-statamic#2214), and reports the same outcomes for that entry as a full scan.
// Only `lhs-a` carries links, so the full scan's counts are that entry's counts.
it('reports the same outcome for one entry under --entry as under a full scan', function (string $field, mixed $value, int $occurrences, int $broken): void {
    lhsMakeEntry('lhs-target', []);
    lhsMakeEntry('lhs-a', [$field => $value]);

    $scoped = lhsScanOutput(['--entry' => 'lhs-a', '--skip-external' => true]);
    $full = lhsScanOutput(['--skip-external' => true]);

    expect($scoped)->toContain('across 1 entry')
        ->and($scoped)->toContain(sprintf('Occurrences:   %d', $occurrences))
        ->and($scoped)->toContain(sprintf('Broken:        %d', $broken))
        ->and($full)->toContain(sprintf('Occurrences:   %d', $occurrences))
        ->and($full)->toContain(sprintf('Broken:        %d', $broken));
})->with([
    'an internal path that resolves' => ['cta_url', '/lhs/lhs-target', 1, 0],
    'an internal path that does not resolve' => ['cta_url', '/lhs/lhs-nowhere', 1, 1],
    'an entry reference that resolves' => ['cta_url', 'entry::lhs-target', 1, 0],
    'an entry reference that does not resolve' => ['cta_url', 'entry::lhs-nowhere', 1, 1],
    'a related entry id that exists' => ['related', ['lhs-target'], 1, 0],
    // An id no entry carries is not recognized as a reference at all, as before this change.
    'a related entry id that does not exist' => ['related', ['lhs-nowhere'], 0, 0],
]);

// --- #2368: a one-entry run is its own scope --------------------------------------------------------

it('reports a link that broke since the same entry was last scanned, past another entry\'s scan', function (): void {
    lhsMakeEntry('lhs-target', []);
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/lhs-target']);
    lhsMakeEntry('lhs-b', ['cta_url' => '/lhs/lhs-target']);

    $options = ['--site' => 'default', '--collection' => LHS_COLLECTION, '--skip-external' => true];

    lhsScanOutput(['--entry' => 'lhs-a', ...$options]);
    lhsScanOutput(['--entry' => 'lhs-b', ...$options]);
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/nowhere']);

    expect(lhsScanOutput(['--entry' => 'lhs-a', ...$options]))->toContain('Newly broken:  1');
});

it('diffs a site and collection scan against the last one, not against a newer one-entry scan', function (): void {
    lhsMakeEntry('lhs-target', []);
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/lhs-target']);
    lhsMakeEntry('lhs-b', ['cta_url' => '/lhs/lhs-target']);

    $options = ['--site' => 'default', '--collection' => LHS_COLLECTION, '--skip-external' => true];

    lhsScanOutput($options);
    lhsScanOutput(['--entry' => 'lhs-b', ...$options]);
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/nowhere']);

    expect(lhsScanOutput($options))->toContain('Newly broken:  1');
});

// --- #172: links that work only through a redirect ----------------------------------------------------

/**
 * Persist a `redirects` global sending each path to an address.
 *
 * @param  array<string, string>  $rules  The target by source.
 */
function lhsMakeRedirects(array $rules): void
{
    $blueprint = Statamic\Facades\Blueprint::makeFromFields(['redirects' => ['type' => 'replicator', 'localizable' => false]]);
    $blueprint->setHandle('redirects');
    $blueprint->setNamespace('globals');
    $blueprint->save();

    /** @var Statamic\Globals\GlobalSet $set */
    $set = GlobalSet::make('redirects');
    $set->title('Redirects');
    $set->sites(['default' => null]);
    $set->save();

    $rows = [];

    foreach ($rules as $source => $target) {
        $rows[] = ['source' => $source, 'target_type' => 'url', 'target_url' => $target, 'enabled' => true, 'order' => 10];
    }

    /** @var Variables $localization */
    $localization = $set->makeLocalization('default');
    /** @var Variables $localization */
    $localization = $localization->data(['redirects' => $rows]);
    $localization->save();
}

/**
 * One stored column by the id of the entry the link is in.
 *
 * @return array<array-key, mixed>
 */
function lhsStored(string $column): array
{
    return DB::table('link_health_occurrences')
        ->where('occurrence_key', 'like', 'entry:%')
        ->orderBy('occurrence_key')
        ->pluck($column)
        ->all();
}

it('reports an external link that redirects apart from broken, with where it ended', function (): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => ['93.184.216.34']);
    Http::fake([
        'https://example.com/old' => Http::response('', 301, ['Location' => 'https://example.com/new']),
        'http://example.com/tidied' => Http::response('', 301, ['Location' => 'https://example.com/tidied']),
        '*' => Http::response('', 200),
    ]);

    // The first two share one URL: two occurrences, and one line in the list.
    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/old']);
    lhsMakeEntry('lhs-b', ['cta_url' => 'https://example.com/old']);
    lhsMakeEntry('lhs-c', ['cta_url' => 'http://example.com/tidied']);

    try {
        $output = lhsScanOutput();

        expect($output)
            ->toContain('Broken:        0')
            ->toContain('Redirected:    3 (1 cosmetic)')
            ->toContain("Newly broken:  0\n\n".ProbeOutcome::Redirected->explanation()."\n  https://example.com/old -> https://example.com/new (hops: 1)\n")
            ->not->toContain('tidied');

        expect(substr_count($output, 'https://example.com/old -> '))->toBe(1);

        expect(lhsStored('outcome'))->toBe(['redirected', 'redirected', 'redirected'])
            ->and(lhsStored('status'))->toBe([200, 200, 200])
            ->and(lhsStored('final_url'))->toBe(['https://example.com/new', 'https://example.com/new', 'https://example.com/tidied'])
            ->and(lhsStored('redirect_hops'))->toBe([1, 1, 1])
            ->and(lhsStored('redirect_change'))->toBe(['substantive', 'substantive', 'cosmetic']);
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});

it('reports an internal link that a redirect rule serves, without any request', function (): void {
    Http::fake();
    lhsMakeEntry('lhs-target', []);
    lhsMakeRedirects(['/lhs/old' => '/lhs/lhs-target']);
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/old']);

    expect(lhsScanOutput(['--collection' => LHS_COLLECTION]))
        ->toContain('Broken:        0')
        ->toContain('Redirected:    1 (0 cosmetic)')
        ->toContain("\n  /lhs/old -> /lhs/lhs-target (hops: 1)\n");

    expect(lhsStored('outcome'))->toBe(['redirected'])
        ->and(lhsStored('status'))->toBe([null])
        ->and(lhsStored('final_url'))->toBe(['/lhs/lhs-target']);

    Http::assertNothingSent();
});

it('counts an internal link that redirect rules loop as broken', function (): void {
    lhsMakeRedirects(['/lhs/here' => '/lhs/there', '/lhs/there' => '/lhs/here']);
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/here']);

    expect(lhsScanOutput(['--collection' => LHS_COLLECTION, '--skip-external' => true]))
        ->toContain('Broken:        1')
        ->toContain('Redirected:    0 (0 cosmetic)')
        ->not->toContain(ProbeOutcome::Redirected->explanation());

    expect(lhsStored('outcome'))->toBe(['redirect_loop'])
        ->and(lhsStored('final_url'))->toBe([null]);
});

it('records an internal cosmetic redirect as ok when those are switched off, and keeps where it ended', function (mixed $setting, string $expected, string $summary): void {
    config(['link_health.redirects' => $setting]);
    $base = rtrim(config()->string('app.url'), '/');
    // No site is served on the `www` host, so the rule's address is where the check ends.
    lhsMakeRedirects(['/lhs/old' => str_replace('://', '://www.', $base).'/lhs/old']);
    lhsMakeEntry('lhs-a', ['cta_url' => $base.'/lhs/old']);

    expect(lhsScanOutput(['--collection' => LHS_COLLECTION, '--skip-external' => true]))
        ->toContain($summary)
        ->and(lhsStored('outcome'))->toBe([$expected])
        ->and(lhsStored('redirect_change'))->toBe(['cosmetic']);
})->with([
    'switched off' => [['report_cosmetic' => false], 'ok', 'Redirected:    0 (0 cosmetic)'],
    'switched on' => [['report_cosmetic' => true], 'redirected', 'Redirected:    1 (1 cosmetic)'],
    'not set' => [[], 'redirected', 'Redirected:    1 (1 cosmetic)'],
]);

it('lists at most the first twenty links to repoint', function (): void {
    $rules = [];

    foreach (range(1, 21) as $n) {
        $rules['/lhs/old-'.$n] = '/lhs/new-'.$n;
        lhsMakeEntry(sprintf('lhs-r%02d', $n), ['cta_url' => '/lhs/old-'.$n]);
    }

    lhsMakeRedirects($rules);

    $output = lhsScanOutput(['--collection' => LHS_COLLECTION, '--skip-external' => true]);

    expect($output)->toContain('Redirected:    21 (0 cosmetic)')
        ->and(preg_match_all('/^  \/lhs\/old-\d+ -> /m', $output))->toBe(20);
});

it('does not report a link that started redirecting as newly broken', function (): void {
    lhsMakeEntry('lhs-target', []);
    lhsMakeEntry('lhs-moved', []);
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/lhs-moved']);
    lhsMakeRedirects(['/lhs/lhs-moved' => '/lhs/lhs-target']);

    $options = ['--collection' => LHS_COLLECTION, '--skip-external' => true];
    lhsScanOutput($options);

    /** @var Statamic\Entries\Entry|null $moved */
    $moved = Entry::find('lhs-moved');
    $moved?->delete();

    expect(lhsScanOutput($options))
        ->toContain('Redirected:    1 (0 cosmetic)')
        ->toContain('Newly broken:  0');
});

// --- #176: links to a section of a page -----------------------------------------------------------------

/**
 * Answer every page the scan renders with one body, instead of rendering it.
 */
function lhsRenderedPage(string $html): void
{
    $kernel = new class($html) implements Kernel
    {
        public function __construct(private readonly string $html) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            return new Response($this->html, 200, ['Content-Type' => 'text/html']);
        }

        public function terminate($request, $response): void {}

        public function getApplication()
        {
            return app();
        }
    };

    app()->instance(Kernel::class, $kernel);
}

it('looks for sections only in a run of its own, and lists each one it does not find', function (): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => ['93.184.216.34']);
    Http::fake([
        'https://example.com/map.pdf*' => Http::response('', 200, ['Content-Type' => 'application/pdf']),
        'https://example.com/gone*' => Http::response('', 404, ['Content-Type' => 'text/html']),
        '*' => Http::response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html']),
    ]);
    lhsRenderedPage('<h2 id="hours"></h2>');

    lhsMakeEntry('lhs-target', []);
    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/visit#hours']);
    lhsMakeEntry('lhs-b', ['cta_url' => 'https://example.com/visit#parking']);
    lhsMakeEntry('lhs-c', ['cta_url' => 'https://example.com/map.pdf#page=2']);
    lhsMakeEntry('lhs-d', ['cta_url' => 'https://example.com/gone#hours']);
    lhsMakeEntry('lhs-e', ['cta_url' => 'entry::lhs-target#parking']);
    lhsMakeEntry('lhs-f', ['cta_url' => '/lhs/lhs-target#hours']);
    lhsMakeEntry('lhs-g', ['cta_url' => '/lhs/lhs-target']);

    try {
        $output = lhsScanOutput(['--collection' => LHS_COLLECTION, '--anchors' => true]);

        expect($output)
            ->toContain("  6 of them name a section of a page.\n")
            ->toContain('Occurrences:   6')
            ->toContain('Broken:        3')
            ->toContain('Unverifiable:  1')
            ->toContain("\n\n".ProbeOutcome::MissingAnchor->explanation()."\n"
                ."  https://example.com/visit#parking — The page has no section named \"parking\"\n"
                ."  entry::lhs-target#parking — The page has no section named \"parking\"\n")
            ->toContain("\n  https://example.com/map.pdf#page=2 — The address is not a web page (application/pdf), so it has no section to check\n");

        expect(lhsStored('outcome'))->toBe(['healthy', 'missing_anchor', 'unverifiable', 'broken', 'missing_anchor', 'ok'])
            ->and(lhsStored('reason'))->toBe([
                null,
                'The page has no section named "parking"',
                'The address is not a web page (application/pdf), so it has no section to check',
                null,
                'The page has no section named "parking"',
                null,
            ])
            ->and(DB::table('link_health_runs')->pluck('scope_anchors')->map(fn (mixed $value): bool => (bool) $value)->all())->toBe([true]);
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});

it('reads no page in a run without the option, and calls the link healthy', function (): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => ['93.184.216.34']);
    Http::fake(['*' => Http::response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html'])]);
    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/visit#parking']);

    try {
        $output = lhsScanOutput(['--collection' => LHS_COLLECTION]);

        expect($output)->toContain('Broken:        0')
            ->not->toContain('name a section')
            ->not->toContain(ProbeOutcome::MissingAnchor->explanation())
            ->and(lhsStored('outcome'))->toBe(['healthy']);

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'GET');
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});

it('reports a missing section as newly broken once, whatever ran in between', function (): void {
    lhsMakeEntry('lhs-target', []);
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/lhs-target#hours']);
    $anchors = ['--collection' => LHS_COLLECTION, '--anchors' => true];
    $status = ['--collection' => LHS_COLLECTION, '--skip-external' => true];

    lhsRenderedPage('<h2 id="hours"></h2>');
    expect(lhsScanOutput($anchors))->toContain('Newly broken:  0');

    lhsRenderedPage('<h2 id="parking"></h2>');
    lhsScanOutput($status);
    expect(lhsScanOutput($anchors))->toContain('Newly broken:  1');

    lhsScanOutput($status);
    expect(lhsScanOutput($anchors))->toContain('Newly broken:  0');
});

// --- #173: findings someone dismissed --------------------------------------------------------------

/**
 * A user who may dismiss findings. Never saved, so no account file is written.
 */
function lhsReviewer(): FileUser
{
    $user = mustBe(FileUser::class, User::make(), 'a user');
    $user->id('uhura');
    $user->email('uhura@example.test');
    $user->set('name', 'Nyota Uhura');
    $user->makeSuper();

    return $user;
}

/**
 * Dismiss the link in one entry in the state the last scan recorded for it.
 */
function lhsDismiss(string $entry, DismissalScope $scope = DismissalScope::Occurrence, ?string $reason = null): LinkDismissal
{
    $key = 'entry:'.LHS_COLLECTION.':'.$entry.':default:cta_url';
    $row = (array) DB::table('link_health_occurrences')->where('occurrence_key', $key)->orderByDesc('run_id')->first();
    $finding = new LinkFinding(
        $key,
        mustBeString($row['value'] ?? null, 'the stored value'),
        mustBeString($row['outcome'] ?? null, 'the stored outcome'),
        is_int($row['status'] ?? null) ? $row['status'] : null,
        is_string($row['final_url'] ?? null) ? $row['final_url'] : null,
    );

    return app(DismissalStore::class)->dismiss($finding, $scope, lhsReviewer(), $reason);
}

/**
 * Answer every external request with a status the test can change between scans.
 */
function lhsAnswerWith(int &$status): void
{
    OutboundUrlGuard::setResolver(fn (string $host): array => ['93.184.216.34']);
    Http::fake(function () use (&$status) {
        return Http::response('', $status);
    });
}

it('leaves a dismissed link out of the report, and still reports the same URL elsewhere', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/missing']);
    lhsMakeEntry('lhs-b', ['cta_url' => '/lhs/missing']);

    $options = ['--skip-external' => true];
    expect(lhsScanOutput($options))
        ->toContain('Broken:        2')
        ->toContain('Dismissed:     0');

    lhsDismiss('lhs-a');

    expect(lhsScanOutput($options))
        ->toContain('Occurrences:   2')
        ->toContain('Broken:        1')
        ->toContain('Dismissed:     1')
        ->not->toContain('dismissed before');

    // The run keeps what was found, so the dismissal hides a finding without losing it
    expect(DB::table('link_health_occurrences')->where('outcome', 'missing')->count())->toBe(4);
});

it('leaves a URL dismissed everywhere out of the report wherever it appears', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/missing']);
    lhsMakeEntry('lhs-b', ['cta_url' => '/lhs/missing']);
    lhsMakeEntry('lhs-c', ['cta_url' => '/lhs/also-missing']);

    $options = ['--skip-external' => true];
    lhsScanOutput($options);
    lhsDismiss('lhs-a', DismissalScope::Url);

    expect(lhsScanOutput($options))
        ->toContain('Broken:        1')
        ->toContain('Dismissed:     2');
});

it('reports a dismissed link again when its status changes, with who dismissed it', function (?string $reason, string $suffix): void {
    $status = 403;
    lhsAnswerWith($status);
    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/members']);

    try {
        lhsScanOutput();
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        lhsDismiss('lhs-a', reason: $reason);
        $this->travelBack();

        expect(lhsScanOutput())
            ->toContain('Broken:        0')
            ->toContain('Dismissed:     1');

        $status = 404;

        expect(lhsScanOutput())
            ->toContain('Broken:        1')
            ->toContain('Dismissed:     0')
            ->toContain(
                "Newly broken:  0\n\nThese links were dismissed before, and have changed since:\n"
                .'  entry:'.LHS_COLLECTION.':lhs-a:default:cta_url is now broken (dismissed as broken by Nyota Uhura on 2026-12-01'.$suffix.")\n"
            );
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
})->with([
    'with a reason' => ['Members only', ': Members only'],
    'without a reason' => [null, ''],
]);

it('reports a finding again after its dismissal is revoked', function (): void {
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/missing']);

    $options = ['--skip-external' => true];
    lhsScanOutput($options);
    $dismissal = lhsDismiss('lhs-a');
    expect(lhsScanOutput($options))->toContain('Broken:        0');

    app(DismissalStore::class)->revoke($dismissal->id, lhsReviewer());

    expect(lhsScanOutput($options))
        ->toContain('Broken:        1')
        ->toContain('Dismissed:     0');
});

it('does not mention a dismissal while its link works, nor call the link newly broken when it fails the same way', function (): void {
    $status = 403;
    lhsAnswerWith($status);
    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/flaky']);

    try {
        lhsScanOutput();
        lhsDismiss('lhs-a');

        $status = 200;
        expect(lhsScanOutput())
            ->toContain('Dismissed:     0')
            ->not->toContain('dismissed before');

        $status = 403;
        expect(lhsScanOutput())
            ->toContain('Dismissed:     1')
            ->toContain('Newly broken:  0');
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});

it('does not report a dismissed external link as changed when external links are skipped', function (): void {
    $status = 403;
    lhsAnswerWith($status);
    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/members']);

    try {
        lhsScanOutput();
        lhsDismiss('lhs-a');

        expect(lhsScanOutput(['--skip-external' => true]))
            ->toContain('Refused:       1')
            ->toContain('Dismissed:     0')
            ->not->toContain('dismissed before');
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});

it('leaves a dismissed link that is not broken out of its count and its list', function (string $url, string $outcome, string $count): void {
    config(['link_health.intranet_hosts' => ['inside.uams.edu']]);
    OutboundUrlGuard::setResolver(fn (string $host): array => match ($host) {
        'inside.uams.edu' => [],
        'payroll.internal' => ['10.0.0.9'],
        default => ['93.184.216.34'],
    });
    Http::fake([
        'https://example.com/old' => Http::response('', 301, ['Location' => 'https://example.com/new']),
        'https://inside.uams.edu/*' => Http::failedConnection('cURL error 6: Could not resolve host'),
        '*' => Http::response('', 200),
    ]);
    lhsMakeEntry('lhs-a', ['cta_url' => $url]);

    try {
        expect(lhsScanOutput())->toContain($count.'1');
        expect(lhsStored('outcome'))->toBe([$outcome]);

        lhsDismiss('lhs-a');

        expect(lhsScanOutput())
            ->toContain($count.'0')
            ->toContain('Dismissed:     1')
            ->not->toContain($url);
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
})->with([
    'a redirect' => ['https://example.com/old', 'redirected', 'Redirected:    '],
    'an unverifiable link' => ['https://inside.uams.edu/policies', 'unverifiable', 'Unverifiable:  '],
    'a refused link' => ['https://payroll.internal/admin', 'refused', 'Refused:       '],
]);

it('leaves a dismissed internal redirect out until its rule sends it elsewhere', function (): void {
    lhsMakeRedirects(['/lhs/old' => '/lhs/new']);
    lhsMakeEntry('lhs-a', ['cta_url' => '/lhs/old']);

    $options = ['--collection' => LHS_COLLECTION, '--skip-external' => true];
    lhsScanOutput($options);
    lhsDismiss('lhs-a');

    expect(lhsScanOutput($options))
        ->toContain('Redirected:    0 (0 cosmetic)')
        ->toContain('Dismissed:     1');

    lhsMakeRedirects(['/lhs/old' => '/lhs/newer']);

    expect(lhsScanOutput($options))
        ->toContain('Redirected:    1 (0 cosmetic)')
        ->toContain('lhs-a:default:cta_url is now redirected (dismissed as redirected by Nyota Uhura');
});

it('lists at most the first twenty links that changed after they were dismissed', function (): void {
    foreach (range(1, 21) as $n) {
        lhsMakeEntry(sprintf('lhs-d%02d', $n), ['cta_url' => 'entry::lhs-draft']);
    }

    $options = ['--collection' => LHS_COLLECTION, '--skip-external' => true];
    lhsScanOutput($options);
    lhsDismiss('lhs-d01', DismissalScope::Url);

    // The target was missing, and is now there but not published
    lhsMakeEntry('lhs-draft', []);
    $draft = mustBe(Statamic\Entries\Entry::class, Entry::find('lhs-draft'), 'the target');
    $draft->published(false);
    $draft->saveQuietly();

    $output = lhsScanOutput($options);

    expect($output)->toContain('Broken:        21')
        ->and(preg_match_all('/ is now unpublished \(dismissed as missing by Nyota Uhura/', $output))->toBe(20);
});

// --- #174: what the scan stores for the report -----------------------------------------------------

it('stores each link\'s place and kind, and marks what broke and what was dismissed', function (): void {
    $status = 200;
    lhsAnswerWith($status);
    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/a']);
    lhsMakeEntry('lhs-b', ['cta_url' => '/lhs/missing']);

    try {
        lhsScanOutput(['--collection' => LHS_COLLECTION]);
        $dismissal = lhsDismiss('lhs-b');

        $status = 404;
        lhsScanOutput(['--collection' => LHS_COLLECTION]);

        $run = DB::table('link_health_runs')->orderByDesc('id');
        $rows = DB::table('link_health_occurrences')
            ->where('run_id', $run->value('id'))
            ->orderBy('occurrence_key')
            ->get(['item_type', 'container', 'item_id', 'site', 'location', 'kind', 'newly_broken', 'dismissal_id', 'dismissed'])
            ->map(fn (object $row): array => array_values((array) $row))
            ->all();

        expect($rows)->toEqual([
            ['entry', LHS_COLLECTION, 'lhs-a', 'default', 'cta_url', 'external', 1, null, 0],
            ['entry', LHS_COLLECTION, 'lhs-b', 'default', 'cta_url', 'internal', 0, $dismissal->id, 1],
        ])->and($run->value('completed_at'))->not->toBeNull()
            ->and($run->value('skipped_external'))->toEqual(0);
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});

it('does not report a broken external link as newly broken after a scan that skipped external links', function (): void {
    $status = 404;
    lhsAnswerWith($status);
    lhsMakeEntry('lhs-a', ['cta_url' => 'https://example.com/gone']);

    try {
        lhsScanOutput();
        lhsScanOutput(['--skip-external' => true]);

        expect(DB::table('link_health_runs')->orderByDesc('id')->value('skipped_external'))->toEqual(1)
            ->and(lhsScanOutput())->toContain('Newly broken:  0');
    } finally {
        OutboundUrlGuard::setResolver(null);
    }
});
