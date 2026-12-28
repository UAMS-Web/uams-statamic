<?php

declare(strict_types=1);

use App\Services\LinkHealth\AnchorChecker;
use App\Services\LinkHealth\AnchorFinding;
use App\Services\LinkHealth\ContentItemType;
use App\Services\LinkHealth\ExternalProber;
use App\Services\LinkHealth\HostThrottle;
use App\Services\LinkHealth\InternalResolver;
use App\Services\LinkHealth\LinkKind;
use App\Services\LinkHealth\LinkOccurrence;
use App\Services\LinkHealth\LinkTarget;
use App\Services\LinkHealth\PageRenderer;
use App\Services\LinkHealth\ProbeOutcome;
use App\Services\LinkHealth\ResolutionState;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Redirects\Support\RedirectRuleMatcher;
use UAMSWeb\Aether\Shared\Http\OutboundUrlGuard;

/**
 * Coverage for looking for the section a link names (UAMS-Web/uams-statamic#176).
 *
 * @command  php artisan test --compact tests/Feature/Services/LinkHealth/AnchorCheckerTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(AnchorChecker::class, AnchorFinding::class);

const AC_URL = 'https://example.com/visit';

beforeEach(function (): void {
    OutboundUrlGuard::setResolver(fn (string $host): array => ['93.184.216.34']);
});

afterEach(function (): void {
    OutboundUrlGuard::setResolver(null);
});

function acOccurrence(string $value, LinkKind $kind = LinkKind::External): LinkOccurrence
{
    return new LinkOccurrence(ContentItemType::Entry, 'ac_pages', 'ac-origin', 'default', 'body', [], $value, $kind, false);
}

/**
 * Probe a link the way the scan does, then look for its section.
 */
function acCheckExternal(string $url): ?AnchorFinding
{
    $prober = new ExternalProber;
    $outcome = $prober->probe($url);

    return acChecker($prober)->check(acOccurrence($url), $outcome, $prober->targetFor($url));
}

function acChecker(?ExternalProber $prober = null, ?RateLimiter $limiter = null): AnchorChecker
{
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->andReturn(new Response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html']));

    return new AnchorChecker(
        $prober ?? new ExternalProber,
        new InternalResolver(new RedirectRuleMatcher),
        new PageRenderer($kernel),
        new HostThrottle($limiter ?? new RateLimiter(Cache::store()), 1000),
    );
}

it('names the section of an address, and none for a special fragment', function (string $address, ?string $expected): void {
    config(['link_health.anchors.special_fragments' => ['!*', '/*', 'chat']]);

    expect(AnchorChecker::fragmentOf($address))->toBe($expected);
})->with([
    'a section' => [AC_URL.'#hours', 'hours'],
    'a section after a query' => [AC_URL.'?a=1#hours', 'hours'],
    'a section named with another hash' => [AC_URL.'#hours#late', 'hours#late'],
    'a section beside a text directive' => [AC_URL.'#hours:~:text=open', 'hours'],
    'a section that contains a special name' => [AC_URL.'#chats', 'chats'],
    'a section that contains top' => [AC_URL.'#topics', 'topics'],
    'no fragment' => [AC_URL, null],
    'an empty fragment' => [AC_URL.'#', null],
    'the top of the page' => [AC_URL.'#top', null],
    'the top of the page, capitalized' => [AC_URL.'#Top', null],
    'only a text directive' => [AC_URL.'#:~:text=open', null],
    'a client-side route' => [AC_URL.'#/visit/hours', null],
    'an older client-side route' => [AC_URL.'#!visit', null],
    'a configured fragment' => [AC_URL.'#chat', null],
]);

it('looks for every section when no special fragments are configured', function (): void {
    config(['link_health.anchors' => []]);

    expect(AnchorChecker::fragmentOf(AC_URL.'#/visit'))->toBe('/visit');
});

it('applies to links to a page that name a section', function (LinkKind $kind, bool $applies): void {
    expect(AnchorChecker::applies(acOccurrence('x#hours', $kind)))->toBe($applies)
        ->and(AnchorChecker::applies(acOccurrence('x', $kind)))->toBeFalse();
})->with([
    'external' => [LinkKind::External, true],
    'first-party' => [LinkKind::FirstPartyOther, true],
    'internal' => [LinkKind::Internal, true],
    'an entry' => [LinkKind::EntryReference, true],
    'a related entry' => [LinkKind::EntryRelation, false],
    'a file' => [LinkKind::AssetReference, false],
    'a term' => [LinkKind::TermReference, false],
    'an email address' => [LinkKind::NonHttp, false],
    'the same page' => [LinkKind::FragmentOnly, false],
]);

it('leaves a link alone when its section is there', function (): void {
    Http::fake(['*' => Http::response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html'])]);

    expect(acCheckExternal(AC_URL.'#hours'))->toBeNull();
});

it('names the section that is missing', function (): void {
    Http::fake(['*' => Http::response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html'])]);

    $finding = acCheckExternal(AC_URL.'#parking');

    expect($finding?->outcome)->toBe(ProbeOutcome::MissingAnchor)
        ->and($finding?->reason)->toBe('The page has no section named "parking"');
});

it('leaves the failure of a page that does not work as it is', function (int $status): void {
    Http::fake(['*' => Http::response('', $status, ['Content-Type' => 'text/html'])]);

    expect(acCheckExternal(AC_URL.'#parking'))->toBeNull();

    // The page is never asked for again to look for a section in it
    Http::assertSentCount(1);
})->with([404, 500]);

it('cannot check a section of something that is not a web page', function (): void {
    Http::fake(['*' => Http::response('', 200, ['Content-Type' => 'application/pdf'])]);

    $finding = acCheckExternal(AC_URL.'#parking');

    expect($finding?->outcome)->toBe(ProbeOutcome::Unverifiable)
        ->and($finding?->reason)->toContain('application/pdf');
});

it('looks for the section a redirect ends at', function (string $location, ?ProbeOutcome $expected): void {
    Http::fake([
        AC_URL.'*' => Http::response('', 301, ['Location' => $location]),
        '*' => Http::response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html']),
    ]);

    expect(acCheckExternal(AC_URL.'#parking')?->outcome)->toBe($expected);
})->with([
    'the same section, which is missing' => ['https://example.com/new', ProbeOutcome::MissingAnchor],
    'another section, which is there' => ['https://example.com/new#hours', null],
    'the top of the page' => ['https://example.com/new#top', null],
]);

it('keeps a redirect to repoint when the page it leads to cannot be searched', function (): void {
    Http::fake([
        AC_URL.'*' => Http::response('', 301, ['Location' => 'https://example.com/new.pdf']),
        '*' => Http::response('', 200, ['Content-Type' => 'application/pdf']),
    ]);

    expect(acCheckExternal(AC_URL.'#parking'))->toBeNull();
});

it('takes a throttle slot for the page it reads', function (): void {
    Http::fake(['*' => Http::response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html'])]);
    $limiter = new class(Cache::store()) extends RateLimiter
    {
        /** @var list<string> */
        public array $hits = [];

        public function hit($key, $decaySeconds = 60)
        {
            $this->hits[] = $key;

            return parent::hit($key, $decaySeconds);
        }
    };

    acChecker(limiter: $limiter)->check(acOccurrence(AC_URL.'#hours'), ProbeOutcome::Healthy, new LinkTarget(200));

    expect($limiter->hits)->toBe([HostThrottle::keyFor(AC_URL)]);
});

it('looks for a section of a page this install serves without a request', function (string $fragment, ?ProbeOutcome $expected): void {
    Http::fake();

    $finding = acChecker()->check(acOccurrence('/visit#'.$fragment, LinkKind::Internal), ResolutionState::Ok, null);

    expect($finding?->outcome)->toBe($expected);
    Http::assertNothingSent();
})->with([
    'there' => ['hours', null],
    'missing' => ['parking', ProbeOutcome::MissingAnchor],
    'special' => ['top', null],
]);

it('leaves an internal link alone when it fails or is to be repointed', function (ResolutionState $state, ?LinkTarget $target): void {
    expect(acChecker()->check(acOccurrence('/visit#parking', LinkKind::Internal), $state, $target))->toBeNull();
})->with([
    'missing' => [ResolutionState::Missing, null],
    'redirected' => [ResolutionState::Redirected, new LinkTarget(finalUrl: '/new#parking', hops: 1)],
    'redirected, but not reported' => [ResolutionState::Ok, new LinkTarget(finalUrl: '/visit/#parking', hops: 1)],
]);

it('cannot check a link whose page has no address', function (): void {
    $finding = acChecker()->check(acOccurrence('entry::ac-gone#parking', LinkKind::EntryReference), ResolutionState::Ok, null);

    expect($finding?->outcome)->toBe(ProbeOutcome::Unverifiable)
        ->and($finding?->reason)->toBe('The link has no page address of its own, so its section was not checked');
});
