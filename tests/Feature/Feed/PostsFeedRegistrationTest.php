<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Assert;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\URL;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;
use UAMSWebAetherPosts\Http\Controllers\Feed\PostsFeedController;

use function Pest\Laravel\get;

/**
 * Which registration serves `{site}/feed.xml` (#1816). `uams-web/aether-posts` registers the
 * route for every site and the site registers none of its own since #1819, so each site's
 * feed has exactly one registration: the add-on's controller, with no middleware. Outside
 * the `web` group a feed response carries no session or XSRF cookie, which is intended: a
 * public feed has no use for either, and they get in the way of caching.
 */
uses(TestCase::class);

/**
 * The relative URL prefix of every configured site, deduplicated the way the router keeps a
 * route that two sites with one prefix both register.
 *
 * @return list<string>
 */
function postsFeedSitePrefixes(): array
{
    $prefixes = [];

    /** @var Illuminate\Support\Collection<string, Statamic\Sites\Site> $sites */
    $sites = Site::all();

    foreach ($sites as $site) {
        $url = $site->url();

        if (is_string($url)) {
            $prefixes[] = trim(URL::makeRelative($url), '/');
        }
    }

    return array_values(array_unique($prefixes));
}

/**
 * The route the router matches for a GET of the given path.
 */
function postsFeedMatchedRoute(string $path): RoutingRoute
{
    return Route::getRoutes()->match(Request::create($path, 'GET'));
}

it('registers each site feed exactly once, as the add-on controller with no middleware', function (): void {
    $prefixes = postsFeedSitePrefixes();

    /** @var list<RoutingRoute> $feedRoutes */
    $feedRoutes = array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RoutingRoute $route): bool => $route->uri() === 'feed.xml' || str_ends_with($route->uri(), '/feed.xml'),
    ));

    $uris = array_map(fn (RoutingRoute $route): string => $route->uri(), $feedRoutes);
    $expected = array_map(fn (string $prefix): string => ltrim($prefix.'/feed.xml', '/'), $prefixes);
    sort($uris);
    sort($expected);

    // One route per site prefix. The router keeps one route per method and URI, the last
    // registered, so the controller check below is what shows the add-on's is the one kept
    expect($prefixes)->not->toBeEmpty()
        ->and($uris)->toBe($expected);

    foreach ($feedRoutes as $route) {
        expect($route->getActionName())->toBe(PostsFeedController::class)
            ->and($route->gatherMiddleware())->toBe([]);
    }
});

it('serves the default site feed from the add-on as RSS 2.0 without session or XSRF cookies', function (): void {
    if (Collection::findByHandle('posts') === null) {
        ContentSubmodule::reportMissing('posts collection');
    }

    expect(postsFeedMatchedRoute('/feed.xml')->getActionName())->toBe(PostsFeedController::class);

    $response = get('/feed.xml');

    $response->assertOk();
    $response->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8');

    /** @var SimpleXMLElement $xml */
    $xml = simplexml_load_string((string) $response->getContent());
    $cookies = array_map(fn ($cookie): string => $cookie->getName(), $response->headers->getCookies());

    expect($xml->getName())->toBe('rss')
        ->and($cookies)->not->toContain('XSRF-TOKEN')
        ->and($cookies)->not->toContain(config()->string('session.cookie'));
});

it('answers a site without posts with the front end missing-page response, from the same registration', function (): void {
    $posts = Collection::findByHandle('posts');

    if ($posts === null) {
        ContentSubmodule::reportMissing('posts collection');
    }

    /** @var Illuminate\Support\Collection<int, string> $postsSites */
    $postsSites = $posts->sites();
    $postsSiteHandles = $postsSites->all();

    /** @var Illuminate\Support\Collection<string, Statamic\Sites\Site> $sites */
    $sites = Site::all();

    // A site with a path prefix whose `posts` collection is not enabled
    $withoutPosts = $sites->first(function (Statamic\Sites\Site $site) use ($postsSiteHandles): bool {
        $url = $site->url();

        return is_string($url)
            && ! in_array($site->handle(), $postsSiteHandles, true)
            && trim(URL::makeRelative($url), '/') !== '';
    });

    if ($withoutPosts === null) {
        Assert::markTestSkipped('No site with a path prefix lacks the posts collection.');
    }

    /** @var string $url */
    $url = $withoutPosts->url();
    $prefix = '/'.trim(URL::makeRelative($url), '/');

    expect(postsFeedMatchedRoute($prefix.'/feed.xml')->getActionName())->toBe(PostsFeedController::class);

    $feed = get($prefix.'/feed.xml');
    $missing = get($prefix.'/feed-for-uhura.xml');

    $feed->assertNotFound();
    $missing->assertNotFound();

    // The host's themed 404 page, not a bare error and not the feed
    expect($feed->headers->get('Content-Type'))->toBe($missing->headers->get('Content-Type'))
        ->and(strlen((string) $feed->getContent()))->toBe(strlen((string) $missing->getContent()));
});
