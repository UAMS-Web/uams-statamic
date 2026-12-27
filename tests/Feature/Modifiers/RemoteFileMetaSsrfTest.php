<?php

declare(strict_types=1);

use App\Modifiers\RemoteFileMeta;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use UAMSWeb\Aether\Shared\Http\OutboundUrlGuard;

uses(TestCase::class);

covers(RemoteFileMeta::class);

/**
 * Wiring tests proving the SSRF egress guard (UAMSWeb\Aether\Shared\Http\OutboundUrlGuard)
 * is applied at the RemoteFileMeta modifier's outbound HEAD request: an
 * internal/loopback/link-local/private target is refused BEFORE any HTTP request, and a
 * DNS name that resolves only to an internal address (including an IPv6 AAAA-only
 * record, UAMS-Web/uams-statamic-archive#1013 F1) is likewise refused before connecting.
 *
 * These cases moved here from the feed URL rules' SSRF test when those rules moved to
 * `uams-web/aether-media-embeds` (#2327). The guard's own allow/deny and pinning logic is
 * covered by the aether-shared add-on's tests/Integration/Http/OutboundUrlGuard*Test.
 * Resolution is injected (OutboundUrlGuard::setResolver) so the DNS-name cases stay offline.
 *
 * @command  php artisan test --compact tests/Feature/Modifiers/RemoteFileMetaSsrfTest.php
 */
// The suite's cache is a file that outlives a test, so one test's stored answer would reach
// the next one asking about the same URL
beforeEach(function (): void {
    config(['cache.default' => 'array']);
});

afterEach(function () {
    // Restore the real A + AAAA resolver so injected state never leaks.
    OutboundUrlGuard::setResolver(null);
});

it('skips the HEAD request in RemoteFileMeta for an internal host', function () {
    Http::fake();

    $meta = (new RemoteFileMeta)->index('http://10.0.0.5/secret.pdf', [], []);

    // No request is made, and the full fallback shape is the url plus the
    // path-derived extension with every header-derived field null — pinning the
    // whole array (not a 3-key subset) so a regression that drops a fallback key
    // is caught.
    Http::assertNothingSent();
    expect($meta)->toBe([
        'duration' => null,
        'height' => null,
        'width' => null,
        'created_at' => null,
        'updated_at' => null,
        'size' => null,
        'mime_type' => null,
        'extension' => 'pdf',
        'url' => 'http://10.0.0.5/secret.pdf',
        'title' => null,
        'description' => null,
    ]);
});

it('skips the HEAD request in RemoteFileMeta for an AAAA-only internal DNS name (F1)', function () {
    OutboundUrlGuard::setResolver(fn (string $host): array => ['fd00::1']);
    Http::fake();

    $meta = (new RemoteFileMeta)->index('http://aaaa-only.internal/secret.pdf', [], []);

    // Refused before any request; only the URL + path-derived extension survive.
    Http::assertNothingSent();
    expect($meta['url'])->toBe('http://aaaa-only.internal/secret.pdf');
    expect($meta['extension'])->toBe('pdf');
    expect($meta['size'])->toBeNull();
    expect($meta['mime_type'])->toBeNull();
});

it('still requests a public host (IP literal) in RemoteFileMeta', function () {
    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '1024',
            'Content-Type' => 'application/pdf',
        ]),
    ]);

    $meta = (new RemoteFileMeta)->index('https://93.184.216.34/doc.pdf', [], []);

    // The public host is fetched and its headers populate the meta.
    Http::assertSentCount(1);
    expect($meta['size'])->not->toBeNull();
    expect($meta['mime_type'])->not->toBeNull();
});

it('still requests a public AAAA DNS host in RemoteFileMeta (no regression)', function () {
    // A normal public IPv6 host resolves and its metadata is returned unchanged.
    OutboundUrlGuard::setResolver(fn (string $host): array => ['2606:2800:220:1:248:1893:25c8:1946']);
    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '2048',
            'Content-Type' => 'application/pdf',
        ]),
    ]);

    $meta = (new RemoteFileMeta)->index('https://ipv6.example.com/doc.pdf', [], []);

    Http::assertSentCount(1);
    expect($meta['size'])->not->toBeNull();
    expect($meta['mime_type'])->toBe('application/pdf');
});

// UAMS-Web/uams-statamic-archive#1768. The link checker may reach a configured intranet host in
// private space. The modifier must not: with `inside.uams.edu` listed in config and resolving to
// its on-network address, it still refuses it before any request.
it('keeps refusing a configured intranet host', function () {
    config(['link_health.intranet_hosts' => ['inside.uams.edu']]);
    OutboundUrlGuard::setResolver(fn (string $host): array => ['10.1.2.3']);
    Http::fake(['*' => Http::response('', 200)]);

    expect((new RemoteFileMeta)->index('https://inside.uams.edu/file.pdf', [], []))
        ->toMatchArray(['size' => null, 'mime_type' => null, 'url' => 'https://inside.uams.edu/file.pdf']);

    Http::assertNothingSent();
});
