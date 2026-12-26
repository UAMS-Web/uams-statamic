<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Prompts\Prompt;
use Laravel\Prompts\Terminal;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Commands\SchemaTemplatesWarmJsonLdCache;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * The `schema-templates:warm-json-ld-cache` command: collect each site's warm URLs, merge them,
 * GET each once, and store the run's summary for the Control Panel (UAMS-Web/uams-statamic#314).
 *
 * Every test runs on the array cache store, so the stored summary never reaches the file cache
 * that other test processes share, and on a fixed clock, so the summary's `at` can be pinned.
 * The sites are replaced with a small fixed set, and the warm config slice has no global
 * references, so the collector reads only each site's homepage.
 *
 * @command  php artisan test --compact tests/Feature/Console/SchemaTemplatesWarmJsonLdCacheCommandTest.php
 */
beforeEach(function (): void {
    Cache::setDefaultDriver('array');
    CarbonImmutable::setTestNow('2026-11-14 08:00:00');
    $this->travelTo(CarbonImmutable::now());

    config(['schema_templates.json_ld_cache.warm' => [
        'global_fallback_site_handle' => null,
        'global_entry_fields_by_collection' => [],
        'global_taxonomy_entry_traversals' => [],
        'homepage_collection_handle' => 'pages',
        'homepage_uri_candidates' => ['/'],
    ]]);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * The warm config snapshot the base config above produces.
 *
 * @return array<string, mixed>
 */
function warmJsonLdBaseSnapshot(): array
{
    return [
        'homepage_collection_handle' => 'pages',
        'homepage_uri_candidates' => ['/'],
        'global_fallback_site_handle' => null,
        'global_entry_field_reference_total_count' => 0,
        'global_taxonomy_traversal_rule_count' => 0,
    ];
}

/**
 * A `pages` home entry with the given published state and absolute URL.
 *
 * @return EntryModel&MockInterface
 */
function warmJsonLdHomeEntry(bool $published, string $absoluteUrl): EntryModel
{
    $collection = Mockery::mock();
    $collection->shouldReceive('handle')->andReturn('pages');

    /** @var EntryModel&MockInterface $entry */
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('published')->andReturn($published);
    $entry->shouldReceive('private')->andReturnFalse();
    $entry->shouldReceive('value')->with('redirect')->andReturnNull();
    $entry->shouldReceive('isRedirect')->andReturnFalse();
    $entry->shouldReceive('collection')->andReturn($collection);
    $entry->shouldReceive('absoluteUrl')->andReturn($absoluteUrl);

    return $entry;
}

/**
 * Replace the sites with the given handles, in order.
 *
 * @param  list<string>  $handles
 */
function warmJsonLdSites(array $handles): void
{
    $sites = [];

    foreach ($handles as $handle) {
        $sites[$handle] = ['name' => ucfirst($handle), 'url' => '/'.$handle.'/', 'locale' => 'en_US'];
    }

    Site::setSites($sites);
}

/**
 * The summary the last run stored for the Control Panel.
 *
 * @return array<string, mixed>|null
 */
function warmJsonLdStoredSummary(): ?array
{
    return app(SchemaJsonLdOutputCache::class)->lastWarmSummary();
}

/**
 * The completion lines the command picks from, copied so a change to the catalog is seen.
 *
 * @return list<string>
 */
function warmJsonLdCompletionMessages(): array
{
    return [
        'The JSON-LD cache has been wrapped in a warm blanket of relevance and tucked in with @context. Sweet dreams, little triples.',
        "You fed the cache a hearty bowl of linked data and gave it a good polish. It's warm, satisfied, and slightly cocky.",
        'Cache warmed. Ego inflated. Your JSON-LD is now ready to flex on unstructured peasants.',
        'The JSON-LD has been spa-treated: exfoliated, massaged, and warmed. It feels prettier than your frontend.',
        "The JSON-LD cache has been meticulously pre-warmed and buffed to perfection. It's now radiating structured confidence.",
        'Schemas gently toasted, cache properly primed. Warm, crisp, and ready to dominate the SERPs.',
        'Semantic polish applied. Buffing complete. The JSON-LD Stache is gleaming, warm, and quietly judging your other caches.',
        "You gave the cache a hearty serving of linked data and a thorough polish. It's warm, satisfied, and mildly arrogant.",
        'You have gently heated the JSON-LD oven and pulled out a perfect batch. Golden brown, fully cached, and ready for action.',
    ];
}

it('merges every site\'s URLs, requests each once, and counts duplicates and failures', function (array $options): void {
    warmJsonLdSites(['alpha', 'beta', 'gamma', 'delta', 'epsilon']);

    $homes = [
        'alpha' => warmJsonLdHomeEntry(true, 'https://alpha.test/'),
        // The same URL as alpha's, so the merge skips it as a duplicate
        'beta' => warmJsonLdHomeEntry(true, 'https://alpha.test/'),
        // Unpublished, so the collector warns and the site contributes no URL
        'gamma' => warmJsonLdHomeEntry(false, 'https://gamma.test/'),
        'delta' => warmJsonLdHomeEntry(true, 'https://delta.test/'),
        'epsilon' => warmJsonLdHomeEntry(true, 'https://epsilon.test/'),
    ];

    EntryFacade::shouldReceive('findByUri')
        ->andReturnUsing(fn (string $uri, string $site): ?EntryModel => $uri === '/' ? ($homes[$site] ?? null) : null);

    Http::fake([
        'alpha.test/*' => Http::response('server error', 500),
        'delta.test/*' => Http::response('ok', 200),
        'epsilon.test/*' => Http::failedConnection(),
    ]);

    expect(Artisan::call('schema-templates:warm-json-ld-cache', $options))->toBe(0);

    // Artisan::call has no TTY, so neither the collecting spinner nor the progress bar is drawn
    expect(Artisan::output())->not->toContain('Collecting JSON-LD warm URLs')
        ->not->toContain('Requesting warm URLs');

    // Each merged URL is requested exactly once, in merge order, with the warmer's User-Agent
    $sent = Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all();
    expect($sent)->toBe(['https://alpha.test/', 'https://delta.test/', 'https://epsilon.test/']);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('User-Agent', 'UAMS-SchemaJsonLdWarmer/1.0'));
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('User-Agent', 'UAMS-SchemaJsonLdWarmer/1.0'));

    expect(warmJsonLdStoredSummary())->toBe([
        'at' => '2026-11-14T08:00:00+00:00',
        'mode' => 'multisite',
        'requested' => 3,
        'skipped_no_url' => 0,
        // alpha answers 500 and epsilon cannot connect; delta succeeds
        'failures' => 2,
        'duplicate_urls_skipped' => 1,
        'urls_merged_count' => 3,
        'per_site_url_counts' => ['alpha' => 1, 'beta' => 1, 'gamma' => 0, 'delta' => 1, 'epsilon' => 1],
        'globals_site_handles_used' => ['alpha' => null, 'beta' => null, 'gamma' => null, 'delta' => null, 'epsilon' => null],
        'slot_schema_object_ids' => [],
        'people_entry_ids' => [],
        'warnings' => [
            '[gamma] Home candidate uri "\/" resolves to an unpublished entry for site gamma.',
            '[gamma] No published homepage found for site gamma using collection pages and uri candidates ["\/"].',
        ],
        'sites' => ['alpha', 'beta', 'gamma', 'delta', 'epsilon'],
        'site' => null,
        'warm_config_snapshot' => warmJsonLdBaseSnapshot(),
    ]);
})->with([
    'no --site option' => [[]],
    'an empty --site option' => [['--site' => '']],
]);

/**
 * Run the command as if STDOUT were a terminal, and answer every message it wrote.
 *
 * No test process has a terminal, so the command's `stdoutIsTerminal()` seam is overridden. The
 * output records each message whatever its verbosity, so a quiet run that drew progress would
 * show it. The Laravel Prompts terminal is swapped for one that reports no terminal, so the
 * collecting spinner renders once instead of forking a child that animates it, and is put back.
 *
 * @param  array<string, mixed>  $options  The command's options, as `--name` keys.
 */
function warmJsonLdRunOnTerminal(array $options = [], bool $decorated = true, int $verbosity = OutputInterface::VERBOSITY_NORMAL): string
{
    $command = new class extends SchemaTemplatesWarmJsonLdCache
    {
        protected function stdoutIsTerminal(): bool
        {
            return true;
        }
    };

    // PHP attributes are not inherited, so the subclass misses the command's #[Signature] and its options
    $command->setDefinition((new SchemaTemplatesWarmJsonLdCache)->getDefinition());
    $command->setLaravel(app());

    $output = new class($verbosity, $decorated) extends BufferedOutput
    {
        public string $written = '';

        /**
         * @param  string|iterable<string>  $messages
         */
        public function write(string|iterable $messages, bool $newline = false, int $options = 0): void
        {
            foreach (is_iterable($messages) ? $messages : [$messages] as $message) {
                $this->written .= $message.($newline ? "\n" : '');
            }

            parent::write($messages, $newline, $options);
        }
    };

    $terminal = new ReflectionProperty(Prompt::class, 'terminal');
    $previous = Prompt::terminal();
    $terminal->setValue(null, new class extends Terminal
    {
        public function isOutputTty(?OutputInterface $output = null): bool
        {
            return false;
        }
    });

    try {
        expect($command->run(new ArrayInput($options), $output))->toBe(0);
    } finally {
        $terminal->setValue(null, $previous);
    }

    return $output->written;
}

/**
 * Two sites whose homes answer after 50 ms each, so the progress bar's 1/25 s redraw
 * limit lets it draw the step between them. Beta's home answers 500 unless told otherwise.
 *
 * @param  bool  $betaFails  Whether beta's home answers 500 rather than 200.
 */
function warmJsonLdTwoSlowSites(bool $betaFails = true): void
{
    warmJsonLdSites(['alpha', 'beta']);

    $homes = [
        'alpha' => warmJsonLdHomeEntry(true, 'https://alpha.test/'),
        'beta' => warmJsonLdHomeEntry(true, 'https://beta.test/'),
    ];

    EntryFacade::shouldReceive('findByUri')
        ->andReturnUsing(fn (string $uri, string $site): ?EntryModel => $uri === '/' ? ($homes[$site] ?? null) : null);

    Http::fake(function (Request $request) use ($betaFails) {
        usleep(50_000);

        return $betaFails && str_contains($request->url(), 'beta.test')
            ? Http::response('server error', 500)
            : Http::response('ok', 200);
    });
}
