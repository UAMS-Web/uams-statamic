<?php

declare(strict_types=1);

use App\Services\PubMed\PubMedEsummaryService;
use Carbon\CarbonInterval;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Tests for PubMedEsummaryService HTTP, caching, and citation enrichment.
 *
 * Mutation, without --covered-only, over this file, PubMedIdentificationTest and WarmPubMedSummariesTest,
 * before UAMS-Web/uams-statamic#2504 changed the caching: 160 tested and 1 timeout on
 * App\Services\PubMed\PubMedEsummaryService (UAMS-Web/uams-statamic#925). The
 * timeout is `$wait++` turned to `$wait--` in the limiter wait loop, which then never ends. The test
 * of how long the limiter wait lasts stops such a loop after its thirtieth sleep
 * (UAMS-Web/uams-statamic#2646).
 *
 * @command  php artisan test --compact tests/Feature/Services/PubMed/PubMedEsummaryServiceTest.php
 */
beforeEach(function () {
    // Clear the cache before each test so PubMed fakes are isolated.
    Cache::flush();
});

it('returns true from pmidExists when the esummary contains a result row', function () {
    Http::fake([
        'eutils.ncbi.nlm.nih.gov/*' => Http::response([
            'result' => [
                '123' => [
                    'uid' => '123',
                    'title' => 'Example',
                ],
            ],
        ], 200),
    ]);

    $service = new PubMedEsummaryService;

    expect($service->pmidExists('123'))->toBeTrue();
    Http::assertSentCount(1);
});

it('adds pubmed_information citation html from a warmed cache without any further http (#865)', function () {
    Http::fake([
        'eutils.ncbi.nlm.nih.gov/*' => Http::response([
            'result' => [
                '456' => [
                    'authors' => [
                        ['name' => 'Doe J'],
                    ],
                    'title' => 'A Study',
                    'source' => 'Journal',
                    'pubdate' => '2020',
                    'volume' => '1',
                    'issue' => '2',
                    'pages' => '3-4',
                    'elocationid' => '',
                ],
            ],
        ], 200),
    ]);

    $service = new PubMedEsummaryService;

    // Warm the cache out of band (one HTTP call), then enrich must read cache-only.
    $service->rememberSummaryRow('456');

    $out = $service->enrichResearchPublicationSelectSets([
        ['pmid' => '456'],
    ]);

    expect($out[0])->toHaveKey('pubmed_information');
    expect(data_get($out, '0.pubmed_information'))->toContain('PMID: 456');
    expect(data_get($out, '0.pubmed_information'))->toContain('View in PubMed');

    // Enrichment added no HTTP of its own: still just the single warming call.
    Http::assertSentCount(1);
});

it('returns empty pubmed_information on a cache miss and never fetches at request time (#865)', function () {
    Http::fake([
        'eutils.ncbi.nlm.nih.gov/*' => Http::response([
            'result' => ['456' => ['title' => 'A Study']],
        ], 200),
    ]);

    $service = new PubMedEsummaryService;

    $out = $service->enrichResearchPublicationSelectSets([
        ['pmid' => '456'],
    ]);

    expect($out[0])->toHaveKey('pubmed_information');
    expect(data_get($out, '0.pubmed_information'))->toBe('');

    // The synchronous augmentation path must never block on PubMed HTTP.
    Http::assertNothingSent();
});

it('cachedSummaryRow never fetches on a miss (#865)', function () {
    Http::fake();

    $service = new PubMedEsummaryService;

    expect($service->cachedSummaryRow('999'))->toBeNull();
    Http::assertNothingSent();
});

it('caches a missing record so a second call makes no further http request', function (array $result) {
    Http::fake([
        'eutils.ncbi.nlm.nih.gov/*' => Http::response(['result' => $result], 200),
    ]);

    $service = new PubMedEsummaryService;

    expect($service->rememberSummaryRow('789'))->toBeFalse();
    expect($service->rememberSummaryRow('789'))->toBeFalse();
    expect($service->cachedSummaryRow('789'))->toBeFalse();
    Http::assertSentCount(1);
})->with([
    'no row' => [[]],
    // What the live service answers for a PMID that does not exist (UAMS-Web/uams-statamic#2504).
    'an error row' => [['789' => ['uid' => '789', 'error' => 'cannot get document summary']]],
]);

it('does not cache a failed request, so the next call asks again (#2504)', function (string|array $body, int $status) {
    Http::fake([
        'eutils.ncbi.nlm.nih.gov/*' => Http::sequence()
            ->push($body, $status)
            ->push(['result' => ['789' => ['uid' => '789']]], 200),
    ]);

    $service = new PubMedEsummaryService;

    expect($service->rememberSummaryRow('789'))->toBeFalse();
    expect($service->cachedSummaryRow('789'))->toBeNull();
    expect($service->rememberSummaryRow('789'))->toBe(['uid' => '789']);
})->with([
    'a server error' => ['', 500],
    'too many requests' => ['', 429],
    'an answer with no result' => [['error' => 'API rate limit exceeded'], 200],
]);

it('logs an answer with no result (#2504)', function () {
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response(['other' => true], 200)]);
    Log::shouldReceive('error')->once()->with('PubMedEsummaryService: No result in the PubMed response for PMID: 789');

    expect((new PubMedEsummaryService)->rememberSummaryRow('789'))->toBeFalse();
});

it('keeps the citation it has while a refresh waits or fails (#2504)', function () {
    $this->freezeTime();
    config()->set('pubmed.cache_ttl_seconds', 100);
    Http::fake([
        'eutils.ncbi.nlm.nih.gov/*' => Http::sequence()
            ->push(['result' => ['789' => ['uid' => '789']]], 200)
            ->push('', 503),
    ]);
    $service = new PubMedEsummaryService;
    $service->rememberSummaryRow('789');

    // Due for a refresh that has not run yet: the page still has its row.
    $this->travel(100)->seconds();
    expect($service->cachedSummaryRow('789'))->toBe(['uid' => '789']);

    // The refresh fails: the row stays.
    expect($service->rememberSummaryRow('789'))->toBe(['uid' => '789']);
    expect($service->cachedSummaryRow('789'))->toBe(['uid' => '789']);
    Http::assertSentCount(2);

    // It goes when a second interval has passed without a good answer.
    $this->travel(99)->seconds();
    expect($service->cachedSummaryRow('789'))->toBe(['uid' => '789']);
    $this->travel(1)->seconds();
    expect($service->cachedSummaryRow('789'))->toBeNull();
});

it('reports a PMID as not verified when PubMed cannot be reached (#2504)', function () {
    Http::fake(fn () => throw new ConnectionException('timed out'));
    Log::shouldReceive('warning')->once()->with(
        'PubMedEsummaryService: Could not reach PubMed to verify PMID: 789',
        ['message' => 'timed out'],
    );

    expect((new PubMedEsummaryService)->pmidExists('789'))->toBeFalse();
});

it('warns that PubMed cannot be reached without the query string of the request (#2521)', function () {
    $reason = 'cURL error 28: Operation timed out for https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esummary.fcgi';
    Http::fake(fn () => throw new ConnectionException($reason.'?id=789&email=a%40example.org&api_key=sample-key'));
    Log::shouldReceive('warning')->once()->with(
        'PubMedEsummaryService: Could not reach PubMed to verify PMID: 789',
        ['message' => $reason],
    );

    expect((new PubMedEsummaryService)->pmidExists('789'))->toBeFalse();
});

/**
 * A summary row with every citation field set.
 *
 * @return array<string, mixed>
 */
function pubmedFullRow(): array
{
    return [
        'authors' => [['name' => 'Doe J'], ['name' => 'Roe K']],
        'title' => 'A Study.',
        'source' => 'J Test',
        'pubdate' => '2020 Jan',
        'volume' => '12',
        'issue' => '3',
        'pages' => '45-67',
        'elocationid' => 'doi: 10.1000/x',
    ];
}

/**
 * The tail every citation ends with, for a PMID.
 */
function pubmedCitationTail(string $pmid, string $elocationid = ''): string
{
    return sprintf('. %s PMID: %s.<br/>View in PubMed: <a href="https://www.ncbi.nlm.nih.gov/pubmed/%s" target="_blank">%s</a>', $elocationid, $pmid, $pmid, $pmid);
}

it('builds the full citation from every field of a summary row', function () {
    expect((new PubMedEsummaryService)->citationHtmlFromSummaryRow(pubmedFullRow(), '42'))
        ->toBe('Doe J, Roe K. A Study. J Test. 2020 Jan; 12(3):45-67'.pubmedCitationTail('42', 'doi: 10.1000/x'));
});

it('builds a citation with every field missing', function () {
    expect((new PubMedEsummaryService)->citationHtmlFromSummaryRow([], '42'))
        ->toBe('.  . '.pubmedCitationTail('42'));
});

it('reads a field that is not text as empty', function () {
    $row = array_map(fn (): array => ['not' => 'text'], pubmedFullRow());
    $row['authors'] = 'not a list';

    expect((new PubMedEsummaryService)->citationHtmlFromSummaryRow($row, '42'))
        ->toBe('.  . '.pubmedCitationTail('42'));
});

it('reads a numeric field as its digits', function () {
    $row = ['title' => 7, 'source' => 8, 'pubdate' => 2020, 'volume' => 12, 'issue' => 3, 'pages' => 45, 'elocationid' => 9];

    expect((new PubMedEsummaryService)->citationHtmlFromSummaryRow($row, '42'))
        ->toBe('. 7 8. 2020; 12(3):45'.pubmedCitationTail('42', '9'));
});

it('adds the volume, issue and pages only when one of them is set', function (array $fields, string $expected) {
    /** @var array<string, mixed> $fields */
    expect((new PubMedEsummaryService)->citationHtmlFromSummaryRow($fields, '42'))
        ->toBe('.  . '.$expected.pubmedCitationTail('42'));
})->with([
    'none' => [[], ''],
    'volume only' => [['volume' => '12'], '; 12'],
    'issue only' => [['issue' => '3'], '; (3)'],
    'pages only' => [['pages' => '45'], '; :45'],
    'volume and pages' => [['volume' => '12', 'pages' => '45'], '; 12:45'],
    'issue zero' => [['volume' => '12', 'issue' => '0'], '; 12'],
    'issue zero alone' => [['issue' => '0'], ''],
    'pages zero' => [['volume' => '12', 'pages' => '0'], '; 12'],
    'issue zero as a number' => [['volume' => '12', 'issue' => 0], '; 12'],
    'pages zero as a number' => [['volume' => '12', 'pages' => 0], '; 12'],
]);

it('returns no sets unchanged when there are none', function () {
    expect((new PubMedEsummaryService)->enrichResearchPublicationSelectSets([]))->toBe([]);
});

it('leaves a set that is not a list alone, and gives a set without a PMID an empty citation', function () {
    Http::fake();

    $out = (new PubMedEsummaryService)->enrichResearchPublicationSelectSets([
        'a' => 'not a set',
        'b' => ['pmid' => '', 'type' => 'x'],
        'c' => ['type' => 'y'],
    ]);

    expect($out)->toBe([
        'a' => 'not a set',
        'b' => ['pmid' => '', 'type' => 'x', 'pubmed_information' => ''],
        'c' => ['type' => 'y', 'pubmed_information' => ''],
    ]);
    Http::assertNothingSent();
});

it('reads a numeric PMID as its digits', function () {
    Cache::store('kept')->put('pubmed_esummary_row_v1:456', ['title' => 'A Study'], 60);

    $out = (new PubMedEsummaryService)->enrichResearchPublicationSelectSets([['pmid' => 456]]);

    expect(data_get($out, '0.pubmed_information'))->toBe('. A Study . '.pubmedCitationTail('456'));
});

it('keeps a citation when a deploy clears the cache', function () {
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response(['result' => ['456' => ['title' => 'A Study']]], 200)]);

    $service = new PubMedEsummaryService;
    $service->rememberSummaryRow('456');

    // What `php artisan cache:clear` does to the default store
    Cache::flush();

    $out = $service->enrichResearchPublicationSelectSets([['pmid' => '456']]);

    expect(data_get($out, '0.pubmed_information'))->toBe('. A Study . '.pubmedCitationTail('456'));

    // The row is still fresh as well, so the next run does not ask for it again
    $service->rememberSummaryRow('456');
    Http::assertSentCount(1);
});

it('reads a PMID that is not text as an empty one', function () {
    // Only an entry cached under the empty PMID can show which key was read
    Cache::store('kept')->put('pubmed_esummary_row_v1:', ['title' => 'Empty key'], 60);

    $out = (new PubMedEsummaryService)->enrichResearchPublicationSelectSets([['pmid' => ['not' => 'text']]]);

    expect(data_get($out, '0.pubmed_information'))->toBe('. Empty key . '.pubmedCitationTail(''));
});

it('gives an empty citation for a cached miss', function () {
    Cache::store('kept')->put('pubmed_esummary_row_v1:456', false, 60);

    $out = (new PubMedEsummaryService)->enrichResearchPublicationSelectSets([['pmid' => '456']]);

    expect(data_get($out, '0.pubmed_information'))->toBe('');
});

it('reports a PMID with no record as not existing', function () {
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response(['result' => []], 200)]);

    expect((new PubMedEsummaryService)->pmidExists('123'))->toBeFalse();
});

it('reads no row from a response that is not a summary', function (string|array $body) {
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response($body, 200)]);

    expect((new PubMedEsummaryService)->rememberSummaryRow('123'))->toBeFalse();
})->with([
    'not JSON' => ['plain text'],
    'no result' => [['other' => true]],
    'a result that is not a list' => [['result' => 'none']],
    'an empty row' => [['result' => ['123' => []]]],
    'a row that is not a list' => [['result' => ['123' => 'row']]],
]);

it('logs the status and reason of a failed request', function () {
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response('', 503)]);
    Log::shouldReceive('error')->once()->with(
        'PubMedEsummaryService: Error fetching PubMed data for PMID: 123',
        ['status' => 503, 'reason' => 'Service Unavailable'],
    );

    expect((new PubMedEsummaryService)->rememberSummaryRow('123'))->toBeFalse();
});

it('sends the PMID, database and format to the summary endpoint', function () {
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response(['result' => ['123' => ['uid' => '123']]], 200)]);

    expect((new PubMedEsummaryService)->rememberSummaryRow('123'))->toBe(['uid' => '123']);

    Http::assertSent(function (HttpRequest $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esummary.fcgi?')
            && ($query['db'] ?? null) === 'pubmed'
            && ($query['retmode'] ?? null) === 'json'
            && ($query['id'] ?? null) === '123';
    });
});

it('bounds each request by the configured timeout', function (mixed $configured, int|float $expected) {
    config()->set('pubmed.request_timeout_seconds', $configured);
    $timeouts = [];
    Http::fake(function (HttpRequest $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'] ?? null;

        return Http::response(['result' => ['123' => ['uid' => '123']]], 200);
    });

    (new PubMedEsummaryService)->rememberSummaryRow('123');

    expect($timeouts)->toBe([$expected]);
})->with([
    'a number' => [25, 25],
    'digits' => ['7', 7],
    'not a number' => [['not' => 'text'], 10],
]);

it('bounds each request by ten seconds when no timeout is configured', function () {
    $pubmed = mustBeArray(config('pubmed'), 'the config');
    unset($pubmed['request_timeout_seconds']);
    config()->set('pubmed', $pubmed);
    $timeouts = [];
    Http::fake(function (HttpRequest $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'] ?? null;

        return Http::response(['result' => ['123' => ['uid' => '123']]], 200);
    });

    (new PubMedEsummaryService)->rememberSummaryRow('123');

    expect($timeouts)->toBe([10]);
});

it('keeps a row for the configured time to live', function (mixed $configured, int $ttl) {
    $this->freezeTime();
    if ($configured === 'unset') {
        $pubmed = mustBeArray(config('pubmed'), 'the config');
        unset($pubmed['cache_ttl_seconds']);
        config()->set('pubmed', $pubmed);
    } else {
        config()->set('pubmed.cache_ttl_seconds', $configured);
    }
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response(['result' => ['123' => ['uid' => '123']]], 200)]);
    $service = new PubMedEsummaryService;

    $service->rememberSummaryRow('123');
    $this->travel($ttl - 1)->seconds();
    $service->rememberSummaryRow('123');
    Http::assertSentCount(1);

    $this->travel(1)->seconds();
    $service->rememberSummaryRow('123');
    Http::assertSentCount(2);
})->with([
    'a number' => [60, 60],
    'digits' => ['90', 90],
    'not a number' => [['not' => 'text'], 604_800],
    'unset' => ['unset', 604_800],
]);

it('waits as long as the limiter says the window has left, and at least the window', function (int $availableIn, int $expected) {
    Sleep::fake();
    RateLimiter::shouldReceive('tooManyAttempts')->with('pubmed_api_requests', 3)->andReturn(true, false);
    RateLimiter::shouldReceive('availableIn')->with('pubmed_api_requests')->andReturn($availableIn);
    RateLimiter::shouldReceive('hit')->once()->with('pubmed_api_requests', 1);
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response(['result' => ['123' => ['uid' => '123']]], 200)]);

    (new PubMedEsummaryService)->rememberSummaryRow('123');

    Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds == $expected, 1);
})->with([
    'none left' => [0, 1],
    'two left' => [2, 2],
]);

it('reads an api_key that is not text as unconfigured', function () {
    config()->set('pubmed.api_key', ['not' => 'text']);

    expect((new PubMedEsummaryService)->maxRequestsPerSecond())->toBe(3);
});

it('reads no row from a failed response, whatever its body says', function () {
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response(['result' => ['123' => ['uid' => '123']]], 500)]);

    expect((new PubMedEsummaryService)->rememberSummaryRow('123'))->toBeFalse();
});

it('sends a numeric api_key and contact email as their digits', function () {
    config()->set('pubmed.api_key', 12345);
    config()->set('pubmed.email', 67890);
    $query = [];
    Http::fake(function (HttpRequest $request) use (&$query) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return Http::response(['result' => ['123' => ['uid' => '123']]], 200);
    });

    (new PubMedEsummaryService)->rememberSummaryRow('123');

    expect($query['api_key'] ?? null)->toBe('12345')
        ->and($query['email'] ?? null)->toBe('67890')
        ->and((new PubMedEsummaryService)->maxRequestsPerSecond())->toBe(10);
});

it('names the tool as configured, trimmed, and as uams-statamic otherwise', function (mixed $configured, string $expected) {
    config()->set('pubmed.tool', $configured);
    $query = [];
    Http::fake(function (HttpRequest $request) use (&$query) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return Http::response(['result' => ['123' => ['uid' => '123']]], 200);
    });

    (new PubMedEsummaryService)->rememberSummaryRow('123');

    expect($query['tool'] ?? null)->toBe($expected);
})->with([
    'a name' => ['  my-tool  ', 'my-tool'],
    'a number' => [5, '5'],
    'blank' => ['   ', 'uams-statamic'],
    'not text' => [['not' => 'text'], 'uams-statamic'],
]);

it('names the tool uams-statamic when none is configured', function () {
    $pubmed = mustBeArray(config('pubmed'), 'the config');
    unset($pubmed['tool']);
    config()->set('pubmed', $pubmed);
    $query = [];
    Http::fake(function (HttpRequest $request) use (&$query) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return Http::response(['result' => ['123' => ['uid' => '123']]], 200);
    });

    (new PubMedEsummaryService)->rememberSummaryRow('123');

    expect($query['tool'] ?? null)->toBe('uams-statamic');
});

it('says exactly why it refuses without a contact email', function (mixed $email) {
    config()->set('pubmed.email', $email);
    Http::fake();

    expect(fn () => (new PubMedEsummaryService)->rememberSummaryRow('123'))->toThrow(
        RuntimeException::class,
        'No PubMed contact email is configured, so an E-utilities request was refused rather than sent anonymously. '
        .'Set `pubmed.email` (environment variable `PUBMED_CONTACT_EMAIL`) to an address NCBI can use to make contact before throttling or blocking this client.'
    );
    Http::assertNothingSent();
})->with([
    'blank' => ['   '],
    'not text' => [['not' => 'text']],
]);

it('says exactly how long it waited when the limiter never clears', function () {
    $this->freezeTime();
    Sleep::fake();
    $slept = 0;
    // A loop that never ends fails here instead of running until the test is stopped
    Sleep::whenFakingSleep(function () use (&$slept): void {
        if (++$slept > 30) {
            throw new LogicException('Waited past the bound.');
        }
    });
    config()->set('pubmed.api_key', null);
    for ($i = 0; $i < 3; $i++) {
        RateLimiter::hit('pubmed_api_requests', 1);
    }

    expect(fn () => (new PubMedEsummaryService)->rememberSummaryRow('123'))->toThrow(
        RuntimeException::class,
        'PubMed E-utilities rate limit did not clear after 30 waits at 3 requests per second. No request was sent.'
    );
    expect($slept)->toBe(30);
});

it('frees a limiter slot one second after taking it', function () {
    $this->freezeTime();
    Http::fake(['eutils.ncbi.nlm.nih.gov/*' => Http::response(['result' => ['123' => ['uid' => '123']]], 200)]);

    (new PubMedEsummaryService)->rememberSummaryRow('123');
    expect(RateLimiter::attempts('pubmed_api_requests'))->toBe(1);

    $this->travel(1)->seconds();

    expect(RateLimiter::attempts('pubmed_api_requests'))->toBe(0);
});

it('sends the api_key without the space around it, and reads a blank one as unconfigured', function () {
    config()->set('pubmed.api_key', '  sample-key  ');
    $query = [];
    Http::fake(function (HttpRequest $request) use (&$query) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return Http::response(['result' => ['123' => ['uid' => '123']]], 200);
    });

    (new PubMedEsummaryService)->rememberSummaryRow('123');
    expect($query['api_key'] ?? null)->toBe('sample-key');

    config()->set('pubmed.api_key', '   ');
    expect((new PubMedEsummaryService)->maxRequestsPerSecond())->toBe(3);
});
