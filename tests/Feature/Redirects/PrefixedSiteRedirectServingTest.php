<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Globals\Variables;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Redirects\Services\NotFoundRedirectResolver;

/**
 * Where a redirect rule on a site whose URL carries a path prefix matches, and where it sends the
 * visitor (UAMS-Web/uams-statamic#2393).
 *
 * The `health` site is served under `/health/`. The link-health scan's #2391 change compares a
 * rule's `source` and `target_url` with an entry's site-relative path, on the premise that a rule
 * is matched against a site-relative request path. These cases serve a `health` request through
 * the `uams-web/aether-redirects` add-on's {@see NotFoundRedirectResolver}, which answers a request
 * about to render a 404, and record what it actually does: which written form of a source matches,
 * and which `Location` each written form of a target produces.
 *
 * The resolver is called rather than requested over HTTP because the isolated Stache base fakes
 * the item filesystem, which a full kernel pass discards (the same reason as
 * `RedirectServingTest`). The subject is the add-on's class, not one in `app/`, so each case
 * declares `coversNothing()`.
 *
 * These cases pin the add-on's behavior today, a known gap: a site-relative source does not match
 * and a site-relative target leaves the site. #2393 decided the add-on is where that is fixed, so
 * when `UAMS-Web/aether-redirects#328` ships, the site-relative cases invert: the source matches,
 * and the target lands under the site URL.
 *
 * @invertsOn UAMS-Web/aether-redirects#328
 *
 * @command  php artisan test --compact tests/Feature/Redirects/PrefixedSiteRedirectServingTest.php
 */
uses(StacheIsolatedTestCase::class);

beforeEach(function (): void {
    /** @var Statamic\Globals\GlobalSet $set */
    $set = GlobalSet::make('redirects');
    $set->title('Redirects');
    // Both sites carry their own list, with no origin, so a rule stored on `health` is read on
    // `health` alone.
    $set->sites(['default' => null, 'health' => null]);
    $set->save();

    foreach (['default', 'health'] as $handle) {
        /** @var Variables $vars */
        $vars = $set->makeLocalization($handle);
        $vars->data(['redirects' => []]);
        $vars->save();
    }
});

/**
 * Store one `url` redirect rule on the `health` site.
 *
 * @param  string  $source  The stored source path.
 * @param  string  $target  The stored target URL.
 */
function prefixedSiteRule(string $source, string $target): void
{
    /** @var Statamic\Globals\GlobalSet $global */
    $global = GlobalSet::findByHandle('redirects');

    /** @var Variables $vars */
    $vars = $global->in('health');
    $vars->data(['redirects' => [[
        'id' => 'prefixed-rule',
        'type' => 'redirect',
        'source' => $source,
        'target_type' => 'url',
        'target_url' => $target,
        'response' => '301',
        'order' => 10,
        'use_regex' => false,
        'enabled' => true,
    ]]]);
    $vars->save();
}

/**
 * The absolute URL of a path under the `health` site.
 *
 * @param  string  $path  The path below the site's URL, with no leading slash.
 */
function healthSiteUrl(string $path): string
{
    /** @var Statamic\Sites\Site $site */
    $site = Site::get('health');

    /** @var string $siteUrl */
    $siteUrl = $site->absoluteUrl();

    return rtrim($siteUrl, '/').'/'.$path;
}

/**
 * Serve a request through the add-on's 404 resolver.
 *
 * @param  string  $url  The absolute request URL.
 * @return array{status: int, location: string|null} The status and `Location` it answered with,
 *                                                   or 200 when it left the 404 to render.
 */
function servePrefixedSiteRequest(string $url): array
{
    // Bind the request the resolver reads its path and site from.
    $request = Request::create($url);
    app()->instance('request', $request);

    $response = app(NotFoundRedirectResolver::class)->responseFor($request);

    if ($response === null) {
        return ['status' => 200, 'location' => null];
    }

    return [
        'status' => $response->getStatusCode(),
        'location' => $response->isRedirection() ? $response->headers->get('Location') : null,
    ];
}

it('serves a request under the prefix from the health site, with the prefix in its path', function (): void {
    $request = Request::create(healthSiteUrl('spine-care'));
    app()->instance('request', $request);

    /** @var Statamic\Sites\Site $current */
    $current = Site::current();

    // The premise the cases below rest on: the request is the `health` site's, and the path a
    // rule is matched against is the one from the host root.
    expect($current->handle())->toBe('health')
        ->and($request->path())->toBe('health/spine-care');
})->coversNothing();

it('matches a source written with the site prefix', function (): void {
    prefixedSiteRule('/health/spine-care', '/health/spine-care-new');

    expect(servePrefixedSiteRequest(healthSiteUrl('spine-care'))['status'])->toBe(301);
})->coversNothing();

it('does not match a source written site-relative', function (): void {
    prefixedSiteRule('/spine-care', '/health/spine-care-new');

    expect(servePrefixedSiteRequest(healthSiteUrl('spine-care'))['status'])->toBe(200);
})->coversNothing();

it('sends a target written with the site prefix to the path under the site', function (): void {
    prefixedSiteRule('/health/spine-care', '/health/spine-care-new');

    expect(servePrefixedSiteRequest(healthSiteUrl('spine-care'))['location'])
        ->toBe(healthSiteUrl('spine-care-new'));
})->coversNothing();

it('sends a target written site-relative to the host root, outside the site', function (): void {
    prefixedSiteRule('/health/spine-care', '/spine-care-new');

    $root = rtrim(Request::create(healthSiteUrl(''))->root(), '/');

    expect(servePrefixedSiteRequest(healthSiteUrl('spine-care'))['location'])
        ->toBe($root.'/spine-care-new')
        ->not->toBe(healthSiteUrl('spine-care-new'));
})->coversNothing();
