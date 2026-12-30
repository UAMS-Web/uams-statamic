<?php

declare(strict_types=1);

use App\Services\LinkHealth\ExternalProber;
use App\Services\LinkHealth\LinkTarget;
use App\Services\LinkHealth\ProbeOutcome;
use App\Services\LinkHealth\RedirectChange;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use UAMSWeb\Aether\Shared\Http\OutboundUrlGuard;

/**
 * Coverage for {@see ExternalProber} — probing external targets through the guard (UAMS-Web/uams-statamic-archive#1766).
 *
 * Resolution is injected via `OutboundUrlGuard::setResolver()` and every response is faked, so
 * the whole file is offline and deterministic: no real DNS, no real sockets. That matters more
 * here than convenience, because the cases worth testing are the ones where a request MUST NOT
 * leave the machine.
 *
 * @command  php artisan test --compact tests/Feature/Services/LinkHealth/ExternalProberTest.php
 */
uses(TestCase::class);

covers(ExternalProber::class);

/** A public address, so the guard permits the host. */
const XP_PUBLIC = '93.184.216.34';

/** Loopback — the guard must refuse a host resolving here. */
const XP_LOOPBACK = '127.0.0.1';

/** The cloud metadata endpoint, the SSRF target this guard exists for. */
const XP_METADATA = '169.254.169.254';

beforeEach(function (): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => [XP_PUBLIC]);
});

afterEach(function (): void {
    // Restore the real resolver so injected state never leaks into a sibling file.
    OutboundUrlGuard::setResolver(null);
});

it('records a success status as healthy', function (): void {
    Http::fake(['*' => Http::response('', 200)]);

    expect((new ExternalProber)->probe('https://example.com/ok'))->toBe(ProbeOutcome::Healthy);
});

it('records a 404 and a 500 as broken', function (int $status): void {
    Http::fake(['*' => Http::response('', $status)]);

    expect((new ExternalProber)->probe('https://example.com/gone'))->toBe(ProbeOutcome::Broken);
})->with([404, 500]);

// --- the guard boundary -----------------------------------------------------
//
// AC2 and AC3. These are the cases the slice exists for: a refusal is its OWN outcome, never
// `Broken`. Reporting an internal-only host as broken would send an editor after a link they
// cannot fix, while concealing that the checker never reached anything.

it('records a host resolving to private space as refused, not broken', function (string $address): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => [$address]);
    Http::fake(['*' => Http::response('', 200)]);

    $outcome = (new ExternalProber)->probe('https://internal.example/thing');

    expect($outcome)->toBe(ProbeOutcome::Refused)
        ->and($outcome)->not->toBe(ProbeOutcome::Broken)
        ->and($outcome->isBroken())->toBeFalse();
})->with([
    'loopback' => [XP_LOOPBACK],
    'cloud metadata link-local' => [XP_METADATA],
    'private class A' => ['10.0.0.5'],
    'private class C' => ['192.168.1.10'],
]);

it('refuses a non-http scheme rather than reporting it broken', function (): void {
    expect((new ExternalProber)->probe('ftp://example.com/file'))->toBe(ProbeOutcome::Refused);
});

// AC3. The hop-three case the ticket names: hop one is public, the redirect target is not.
it('refuses a redirect that pivots into private space, without following it', function (): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => $host === 'evil.example'
        ? [XP_PUBLIC]
        : [XP_METADATA]);

    Http::fake([
        'evil.example/*' => Http::response('', 302, ['Location' => 'http://metadata.internal/latest']),
        '*' => Http::response('', 200),
    ]);

    expect((new ExternalProber)->probe('https://evil.example/start'))->toBe(ProbeOutcome::Refused);
});

// --- the HEAD -> GET retry --------------------------------------------------

it('retries with GET on a status where a HEAD rejection proves nothing', function (int $status): void {
    // Many servers refuse HEAD outright. Treating that as broken manufactures false positives on
    // sites that are perfectly fine, so the verdict waits for the GET.
    Http::fakeSequence()->push('', $status)->push('', 200);

    expect((new ExternalProber)->probe('https://example.com/head-hostile'))->toBe(ProbeOutcome::Healthy);
})->with([400, 403, 405, 406, 501]);

it('keeps the broken verdict when the GET retry also fails', function (): void {
    Http::fakeSequence()->push('', 403)->push('', 404);

    expect((new ExternalProber)->probe('https://example.com/really-gone'))->toBe(ProbeOutcome::Broken);
});

it('does not retry a status that is already conclusive', function (): void {
    // A 404 from HEAD is evidence. A second request would be a wasted round trip against every
    // broken link in the corpus.
    Http::fakeSequence()->push('', 404)->push('', 200);

    expect((new ExternalProber)->probe('https://example.com/gone'))->toBe(ProbeOutcome::Broken);
});

// --- fan-out ----------------------------------------------------------------

it('caches an outcome across direct probe calls, not only inside probeAll', function (): void {
    Http::fake(['*' => Http::response('', 200)]);
    $prober = new ExternalProber;

    // `probeAll()` de-duplicates before it ever calls `probe()`, so the two guards mask each
    // other and only a direct repeat exercises the cache itself.
    $prober->probe('https://example.com/same');
    $prober->probe('https://example.com/same');

    Http::assertSentCount(1);
    expect($prober->attemptCount())->toBe(1);
});

it('does not retry a guard refusal with GET', function (): void {
    Http::fake(['*' => Http::response('', 200)]);
    $prober = new ExternalProber;

    // AC2: a refusal is terminal. The guard throws before reaching the transport, so the request
    // count cannot see a second attempt and `attemptCount()` is the only observable.
    expect($prober->probe('http://127.0.0.1/internal'))->toBe(ProbeOutcome::Refused)
        ->and($prober->attemptCount())->toBe(1);

    Http::assertNothingSent();
});

it('probes a repeated URL once and reuses the outcome', function (): void {
    Http::fake(['*' => Http::response('', 200)]);
    $prober = new ExternalProber;

    $outcomes = $prober->probeAll(array_fill(0, 12, 'https://example.com/shared'));

    // AC5 is a claim about REQUESTS, so it is asserted against the transport. `probedCount()`
    // counts distinct URLs cached, which is 1 here however many requests went out — it cannot
    // see a missing cache and must not be the assertion that stands for the fan-out.
    Http::assertSentCount(1);

    expect($outcomes)->toBe(['https://example.com/shared' => ProbeOutcome::Healthy])
        ->and($prober->probedCount())->toBe(1);
});

it('keeps distinct URLs distinct', function (): void {
    Http::fake([
        'example.com/ok' => Http::response('', 200),
        'example.com/gone' => Http::response('', 404),
    ]);
    $prober = new ExternalProber;

    $outcomes = $prober->probeAll([
        'https://example.com/ok',
        'https://example.com/gone',
        'https://example.com/ok',
    ]);

    expect($outcomes)->toBe([
        'https://example.com/ok' => ProbeOutcome::Healthy,
        'https://example.com/gone' => ProbeOutcome::Broken,
    ])->and($prober->probedCount())->toBe(2);
});

// --- UAMS-Web/uams-statamic-archive#1768: configured intranet hosts --------------------------------------------------------
//
// `inside.uams.edu` resolves to private space on the UAMS network, where production scans. A
// listed host is FETCHED past the guard's private-address refusal; if it still cannot be reached
// it is `Unverifiable` with its reason, and if it answers with a failure it is still `Broken`.

/** A placeholder RFC1918 address standing in for the private address `inside.uams.edu` resolves to on-network. It is not a measured value (UAMS-Web/uams-statamic-archive#2780). */
const XP_INTRANET = '10.1.2.3';

it('fetches a configured intranet host resolving to private space', function (): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => [XP_INTRANET]);
    Http::fake(['*' => Http::response('', 200)]);

    $prober = new ExternalProber(['inside.uams.edu']);

    expect($prober->probe('https://inside.uams.edu/page'))->toBe(ProbeOutcome::Healthy)
        ->and($prober->reasonFor('https://inside.uams.edu/page'))->toBeNull();

    Http::assertSentCount(1);
});

it('keeps a genuine failure on a reachable intranet host broken', function (int $status): void {
    // The unverifiable path must not swallow real failures: the host answered, so this is news.
    OutboundUrlGuard::setResolver(fn (string $host): array => [XP_INTRANET]);
    Http::fake(['*' => Http::response('', $status)]);

    $outcome = (new ExternalProber(['inside.uams.edu']))->probe('https://inside.uams.edu/gone');

    expect($outcome)->toBe(ProbeOutcome::Broken)
        ->and($outcome->isBroken())->toBeTrue();
})->with([404, 500]);

it('reports a configured intranet host that never answers as unverifiable, with the reason', function (): void {
    // What a scan run OFF the UAMS network sees: the name does not resolve for it.
    OutboundUrlGuard::setResolver(fn (string $host): array => []);
    Http::fake(['*' => Http::failedConnection('cURL error 6: Could not resolve host: inside.uams.edu')]);

    $prober = new ExternalProber(['inside.uams.edu']);
    $outcome = $prober->probe('https://inside.uams.edu/page');

    expect($outcome)->toBe(ProbeOutcome::Unverifiable)
        ->and($outcome->isBroken())->toBeFalse()
        ->and($prober->reasonFor('https://inside.uams.edu/page'))->toContain('Could not resolve host');

    // HEAD, then the GET retry a transport failure earns, before the verdict.
    expect($prober->attemptCount())->toBe(2);
});

it('reports a configured intranet host the guard still refuses as unverifiable, with the refusal', function (): void {
    // A listed name pointed at loopback is refused by the guard; it is still not a broken link.
    OutboundUrlGuard::setResolver(fn (string $host): array => [XP_LOOPBACK]);
    Http::fake(['*' => Http::response('', 200)]);

    $prober = new ExternalProber(['inside.uams.edu']);

    expect($prober->probe('https://inside.uams.edu/page'))->toBe(ProbeOutcome::Unverifiable)
        ->and($prober->reasonFor('https://inside.uams.edu/page'))->toStartWith('Refusing host')
        ->and($prober->attemptCount())->toBe(1);

    Http::assertNothingSent();
});

it('keeps a failure after a listed host answered, rather than calling it unverifiable', function (string $case): void {
    // "Unverifiable" means the listed host itself never answered. Once it has answered — here with
    // a redirect — the host was reached, and what failed afterwards is judged like any other link.
    OutboundUrlGuard::setResolver(fn (string $host): array => match ($host) {
        'inside.uams.edu' => [XP_INTRANET],
        'payroll.internal' => ['10.0.0.9'],
        default => [],
    });

    Http::fake(match ($case) {
        'redirect to an unlisted private host' => [
            'inside.uams.edu/*' => Http::response('', 302, ['Location' => 'https://payroll.internal/admin']),
        ],
        'redirect to a dead public host' => [
            'inside.uams.edu/*' => Http::response('', 302, ['Location' => 'https://gone.example/page']),
            'gone.example/*' => Http::failedConnection(),
        ],
        'redirect loop' => [
            'inside.uams.edu/*' => Http::response('', 302, ['Location' => 'https://inside.uams.edu/loop']),
        ],
        default => throw new InvalidArgumentException('Unknown case: '.$case),
    });

    $prober = new ExternalProber(['inside.uams.edu']);
    $outcome = $prober->probe('https://inside.uams.edu/start');

    expect($outcome)->not->toBe(ProbeOutcome::Unverifiable)
        ->and($outcome)->toBe(match ($case) {
            'redirect to an unlisted private host' => ProbeOutcome::Refused,
            'redirect to a dead public host' => ProbeOutcome::Unreachable,
            default => ProbeOutcome::Broken,
        })
        ->and($prober->reasonFor('https://inside.uams.edu/start'))->not->toBeNull();
})->with([
    'redirect to an unlisted private host',
    'redirect to a dead public host',
    'redirect loop',
]);

it('leaves an unlisted private host refused and an unlisted dead host unreachable', function (): void {
    // The exception is for listed hosts only; nothing else changes meaning.
    OutboundUrlGuard::setResolver(fn (string $host): array => $host === 'internal.example' ? [XP_INTRANET] : []);
    Http::fake(['*' => Http::failedConnection()]);

    $prober = new ExternalProber(['inside.uams.edu']);

    expect($prober->probe('https://internal.example/x'))->toBe(ProbeOutcome::Refused)
        ->and($prober->probe('https://dead.example/x'))->toBe(ProbeOutcome::Unreachable)
        ->and($prober->probe('https://evil.inside.uams.edu/x'))->toBe(ProbeOutcome::Unreachable);
});

it('reads the intranet hosts from config when none are passed', function (): void {
    config(['link_health.intranet_hosts' => ['intra.example']]);
    OutboundUrlGuard::setResolver(fn (string $host): array => [XP_INTRANET]);
    Http::fake(['*' => Http::response('', 200)]);

    $prober = new ExternalProber;

    expect($prober->isIntranetUrl('https://intra.example/a'))->toBeTrue()
        ->and($prober->isIntranetUrl('https://inside.uams.edu/a'))->toBeFalse()
        ->and($prober->probe('https://intra.example/a'))->toBe(ProbeOutcome::Healthy);
});

it('prefers an explicitly passed host list over the configured one', function (): void {
    // Config lists inside.uams.edu by default; an explicit list replaces it rather than adding.
    $prober = new ExternalProber(['other.example']);

    expect($prober->isIntranetUrl('https://other.example/a'))->toBeTrue()
        ->and($prober->isIntranetUrl('https://inside.uams.edu/a'))->toBeFalse();
});

it('lists inside.uams.edu by default', function (): void {
    expect(config('link_health.intranet_hosts'))->toBe(['inside.uams.edu'])
        ->and((new ExternalProber)->isIntranetUrl('https://inside.uams.edu/'))->toBeTrue();
});

it('ignores a malformed intranet-hosts config rather than widening the guard', function (mixed $configured): void {
    config(['link_health.intranet_hosts' => $configured]);
    OutboundUrlGuard::setResolver(fn (string $host): array => [XP_INTRANET]);
    Http::fake(['*' => Http::response('', 200)]);

    expect((new ExternalProber)->probe('https://inside.uams.edu/page'))->toBe(ProbeOutcome::Refused);
})->with([
    'a bare string' => ['inside.uams.edu'],
    'null' => [null],
    'non-string entries' => [[1, true, ['inside.uams.edu']]],
]);

it('explains every outcome to an editor, and says an unverifiable link is not broken', function (): void {
    foreach (ProbeOutcome::cases() as $case) {
        expect($case->explanation())->not->toBe('');
    }

    expect(ProbeOutcome::Unverifiable->explanation())->toContain('not reported as broken')
        ->and(ProbeOutcome::Refused->explanation())->toContain('not permitted');
});

// --- transport bounds -------------------------------------------------------
//
// The guard follows redirects itself, one faked request per hop, and a fake callback receives
// the request's transport options, so the redirect cap and both timeouts are observable
// without a live server.

it('sends each request with a 10s total timeout and a 5s connect timeout', function (): void {
    $seen = [];
    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen[] = [$options['timeout'] ?? null, $options['connect_timeout'] ?? null];

        return Http::response('', 200);
    });

    (new ExternalProber)->probe('https://example.com/ok');

    expect($seen)->toBe([[10, 5]]);
});

it('follows up to five redirects, and treats a sixth as broken', function (int $redirects, ProbeOutcome $expected): void {
    // `/hop/N` redirects to `/hop/N+1` until N reaches the chain length, then answers 200.
    Http::fake(function (Request $request) use ($redirects) {
        $hop = (int) basename((string) parse_url($request->url(), PHP_URL_PATH));

        return $hop < $redirects
            ? Http::response('', 302, ['Location' => 'https://example.com/hop/'.($hop + 1)])
            : Http::response('', 200);
    });

    $prober = new ExternalProber;
    $outcome = $prober->probe('https://example.com/hop/0');

    expect($outcome)->toBe($expected);

    if ($expected === ProbeOutcome::Broken) {
        expect($prober->reasonFor('https://example.com/hop/0'))->toStartWith('Too many redirects');
    }
})->with([
    'five redirects' => [5, ProbeOutcome::Redirected],
    'six redirects' => [6, ProbeOutcome::Broken],
]);

// --- identifying the checker (#2258) ------------------------------------------
//
// Wikimedia refuses an automated client that sends only `GuzzleHttp/7`, by HEAD and by GET, so
// every Wikidata and Wikipedia link read as broken until the checker named itself.

it('sends a User-Agent naming the checker and the configured contact on every hop and verb', function (): void {
    config(['link_health.user_agent_contact' => 'https://example.org/contact']);
    $agents = [];
    Http::fake(function (Request $request) use (&$agents) {
        $agents[] = [$request->method(), $request->header('User-Agent')[0] ?? null];

        // HEAD is refused, so the verdict waits for a GET that is redirected once.
        return match (true) {
            $request->method() === 'HEAD' => Http::response('', 403),
            str_ends_with($request->url(), '/start') => Http::response('', 301, ['Location' => 'https://example.com/end']),
            default => Http::response('', 200),
        };
    });

    expect((new ExternalProber)->probe('https://example.com/start'))->toBe(ProbeOutcome::Redirected)
        ->and($agents)->toBe([
            ['HEAD', 'UAMS-LinkHealth/1.0 (+https://example.org/contact)'],
            ['GET', 'UAMS-LinkHealth/1.0 (+https://example.org/contact)'],
            ['GET', 'UAMS-LinkHealth/1.0 (+https://example.org/contact)'],
        ]);
});

it('builds the User-Agent from the contact, trimmed, or from the product alone when there is none', function (mixed $contact, string $expected): void {
    config(['link_health.user_agent_contact' => $contact]);

    expect((new ExternalProber)->userAgent())->toBe($expected);
})->with([
    'a URL' => ['https://example.org/contact', 'UAMS-LinkHealth/1.0 (+https://example.org/contact)'],
    'padded with spaces' => ['  ops@example.org  ', 'UAMS-LinkHealth/1.0 (+ops@example.org)'],
    'empty' => ['', 'UAMS-LinkHealth/1.0'],
    'only spaces' => ['   ', 'UAMS-LinkHealth/1.0'],
    'not a string' => [null, 'UAMS-LinkHealth/1.0'],
]);

it('names this repository as the default contact', function (): void {
    expect(config('link_health.user_agent_contact'))->toBe('https://github.com/UAMS-Web/uams-statamic');
});

// --- rate limiting (#2258) ----------------------------------------------------

it('reports a 429 as unverifiable with the delay the host asked for, without retrying', function (): void {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => '120'])]);
    $prober = new ExternalProber;

    expect($prober->probe('https://example.com/slow-down'))->toBe(ProbeOutcome::Unverifiable)
        ->and(ProbeOutcome::Unverifiable->isBroken())->toBeFalse()
        ->and($prober->attemptCount())->toBe(1)
        ->and($prober->reasonFor('https://example.com/slow-down'))->toBe('The host answered 429 Too Many Requests; it asked to retry after 120');
});

it('reports a 429 on the GET retry as unverifiable, and one with no Retry-After with the bare reason', function (): void {
    Http::fakeSequence()->push('', 403)->push('', 429);
    $prober = new ExternalProber;

    expect($prober->probe('https://example.com/head-hostile-then-slow'))->toBe(ProbeOutcome::Unverifiable)
        ->and($prober->attemptCount())->toBe(2)
        ->and($prober->reasonFor('https://example.com/head-hostile-then-slow'))->toBe('The host answered 429 Too Many Requests');
});

it('reads a padded Retry-After as its value, and a blank one as no delay', function (string $header, string $expected): void {
    // Guzzle trims every header value it stores, which is what lets the reason use it as given.
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => $header])]);
    $prober = new ExternalProber;
    $prober->probe('https://example.com/padded');

    expect($prober->reasonFor('https://example.com/padded'))->toBe($expected);
})->with([
    'padded' => ['  120  ', 'The host answered 429 Too Many Requests; it asked to retry after 120'],
    'blank' => ['   ', 'The host answered 429 Too Many Requests'],
]);

it('keeps no reason for a failing status other than 429', function (): void {
    Http::fake(['*' => Http::response('', 404, ['Retry-After' => '120'])]);
    $prober = new ExternalProber;

    expect($prober->probe('https://example.com/gone-for-good'))->toBe(ProbeOutcome::Broken)
        ->and($prober->reasonFor('https://example.com/gone-for-good'))->toBeNull();
});

// --- redirected links (#172) --------------------------------------------------
//
// A link that works only through a redirect is advice to repoint it, never a broken link, and it
// carries what an editor needs: where it ended, and how far away that is.

it('reports a link that answers after redirecting as redirected, with where it ended', function (int $hops): void {
    Http::fake(function (Request $request) use ($hops) {
        $hop = (int) basename((string) parse_url($request->url(), PHP_URL_PATH));

        return $hop < $hops
            ? Http::response('', 301, ['Location' => '/hop/'.($hop + 1)])
            : Http::response('', 200);
    });

    $prober = new ExternalProber;
    $outcome = $prober->probe('https://example.com/hop/0');

    expect($outcome)->toBe(ProbeOutcome::Redirected)
        ->and($outcome->isBroken())->toBeFalse()
        ->and($prober->targetFor('https://example.com/hop/0'))
        ->toEqual(new LinkTarget(200, 'https://example.com/hop/'.$hops, $hops, RedirectChange::Substantive));
})->with([
    'one hop' => [1],
    'three hops' => [3],
]);

it('keeps the status and no redirect for a link that answers directly', function (int $status, ProbeOutcome $expected): void {
    Http::fake(['*' => Http::response('', $status)]);
    $prober = new ExternalProber;

    expect($prober->probe('https://example.com/direct'))->toBe($expected)
        ->and($prober->targetFor('https://example.com/direct'))->toEqual(new LinkTarget($status));
})->with([
    'a page that is there' => [200, ProbeOutcome::Healthy],
    'a page that is not' => [404, ProbeOutcome::Broken],
]);

it('reports a link that redirects to a missing page as broken, and keeps where it ended', function (): void {
    Http::fake([
        'https://example.com/old' => Http::response('', 301, ['Location' => 'https://example.com/new']),
        '*' => Http::response('', 404),
    ]);
    $prober = new ExternalProber;

    expect($prober->probe('https://example.com/old'))->toBe(ProbeOutcome::Broken)
        ->and($prober->targetFor('https://example.com/old'))
        ->toEqual(new LinkTarget(404, 'https://example.com/new', 1, RedirectChange::Substantive));
});

it('reports a redirect loop as broken, with no destination', function (): void {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://example.com/loop'])]);
    $prober = new ExternalProber;

    expect($prober->probe('https://example.com/loop'))->toBe(ProbeOutcome::Broken)
        ->and($prober->targetFor('https://example.com/loop'))->toBeNull()
        ->and($prober->reasonFor('https://example.com/loop'))->toStartWith('Too many redirects');
});

it('has no target for a link that never answered', function (): void {
    Http::fake(['*' => Http::failedConnection()]);
    $prober = new ExternalProber;

    expect($prober->probe('https://gone.example/page'))->toBe(ProbeOutcome::Unreachable)
        ->and($prober->targetFor('https://gone.example/page'))->toBeNull();
});

it('reports a cosmetic redirect as redirected, or as healthy when those are switched off', function (?bool $report, ProbeOutcome $expected): void {
    if ($report !== null) {
        config(['link_health.redirects.report_cosmetic' => $report]);
    }

    Http::fake([
        'http://example.com/page' => Http::response('', 301, ['Location' => 'https://www.example.com/page/']),
        '*' => Http::response('', 200),
    ]);
    $prober = new ExternalProber;

    // Where it ended is kept either way, so switching the reports off loses nothing.
    expect($prober->probe('http://example.com/page'))->toBe($expected)
        ->and($prober->targetFor('http://example.com/page'))
        ->toEqual(new LinkTarget(200, 'https://www.example.com/page/', 1, RedirectChange::Cosmetic));
})->with([
    'by default' => [null, ProbeOutcome::Redirected],
    'switched on' => [true, ProbeOutcome::Redirected],
    'switched off' => [false, ProbeOutcome::Healthy],
]);

it('reports cosmetic redirects when the setting is absent', function (): void {
    config(['link_health.redirects' => []]);
    Http::fake([
        'https://example.com/page' => Http::response('', 301, ['Location' => '/page/']),
        '*' => Http::response('', 200),
    ]);

    expect((new ExternalProber)->probe('https://example.com/page'))->toBe(ProbeOutcome::Redirected);
});

it('still reports a substantive redirect when cosmetic ones are switched off', function (): void {
    config(['link_health.redirects.report_cosmetic' => false]);
    Http::fake([
        'https://example.com/old' => Http::response('', 301, ['Location' => 'https://example.com/new']),
        '*' => Http::response('', 200),
    ]);

    expect((new ExternalProber)->probe('https://example.com/old'))->toBe(ProbeOutcome::Redirected);
});

it('carries the link\'s section to where it ended, unless the redirect names its own', function (string $location, string $final): void {
    Http::fake([
        'https://example.com/old*' => Http::response('', 301, ['Location' => $location]),
        '*' => Http::response('', 200),
    ]);
    $prober = new ExternalProber;
    $prober->probe('https://example.com/old#hours');

    expect($prober->targetFor('https://example.com/old#hours')?->finalUrl)->toBe($final);
})->with([
    'a redirect with no section' => ['https://example.com/new', 'https://example.com/new#hours'],
    'a redirect with its own section' => ['https://example.com/new#visit', 'https://example.com/new#visit'],
]);

it('reports a link that redirects back to itself as healthy', function (): void {
    // A host that sets a cookie and sends the visitor back: there is nowhere to repoint the link.
    Http::fakeSequence()
        ->push('', 302, ['Location' => 'https://example.com/check'])
        ->push('', 302, ['Location' => 'https://example.com/page'])
        ->push('', 200);
    $prober = new ExternalProber;

    expect($prober->probe('https://example.com/page'))->toBe(ProbeOutcome::Healthy)
        ->and($prober->targetFor('https://example.com/page'))->toEqual(new LinkTarget(200));
});

// --- #176: the sections of a page ---------------------------------------------------------------------

it('reads the sections of a page with one GET, however many of them are linked', function (): void {
    Http::fake(['*' => Http::response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html'])]);
    $prober = new ExternalProber;
    $prober->probe('https://example.com/visit#hours');

    expect($prober->pageAnchors('https://example.com/visit#hours')->has('hours'))->toBeTrue()
        ->and($prober->pageAnchors('https://example.com/visit#parking')->has('parking'))->toBeFalse();

    expect(Http::recorded()->map(fn (array $pair): string => $pair[0]->method().' '.$pair[0]->url())->all())->toBe([
        'HEAD https://example.com/visit#hours',
        'GET https://example.com/visit',
    ]);
});

it('never fetches the body of a page while it only probes', function (): void {
    Http::fake(['*' => Http::response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html'])]);

    (new ExternalProber)->probe('https://example.com/visit#hours');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'HEAD');
});

it('does not download a file to look for a section in it', function (): void {
    Http::fake(['*' => Http::response('', 200, ['Content-Type' => 'application/pdf'])]);
    $prober = new ExternalProber;
    $prober->probe('https://example.com/map.pdf#page=2');

    expect($prober->pageAnchors('https://example.com/map.pdf#page=2')->problem)->toContain('application/pdf');

    Http::assertSentCount(1);
});

it('reads the page when the probe named no type', function (): void {
    Http::fake(fn (Request $request) => Http::response('<h2 id="hours"></h2>', 200, $request->method() === 'GET' ? ['Content-Type' => 'text/html'] : []));
    $prober = new ExternalProber;
    $prober->probe('https://example.com/visit#hours');

    expect($prober->pageAnchors('https://example.com/visit#hours')->has('hours'))->toBeTrue();
});

it('says why a page could not be read', function (): void {
    Http::fake(['https://example.com/gone' => Http::response('', 500), 'https://example.com/slow' => Http::failedConnection('cURL error 28: timed out')]);
    $prober = new ExternalProber;

    expect($prober->pageAnchors('https://example.com/gone#hours')->problem)->toContain('status 500')
        ->and($prober->pageAnchors('https://example.com/slow#hours')->problem)->toStartWith('The page could not be read: cURL error 28');
});
