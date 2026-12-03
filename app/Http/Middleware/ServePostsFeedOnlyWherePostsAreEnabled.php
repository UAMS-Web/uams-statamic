<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\Feed\PostsFeedController;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection as SupportCollection;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Http\Controllers\FrontendController;
use Statamic\Sites\Site as SiteObject;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets `{site}/feed.xml` reach {@see PostsFeedController} only on a site whose `posts`
 * collection is enabled (#1705).
 *
 * The feed route is registered under every site's prefix, because choosing the
 * sites while routes load would read the Stache on every boot, console commands
 * included, and a cached collection whose class can no longer be loaded would then
 * stop every `artisan` command, the cache clears among them. This middleware makes
 * the same choice per request instead. A site without the collection is handed to
 * the normal front end ({@see FrontendController::index}) for the URL, which is what
 * served it when no feed route was registered for it: Statamic's 404 page.
 */
final class ServePostsFeedOnlyWherePostsAreEnabled
{
    /**
     * The syndicated collection.
     */
    private const string COLLECTION = 'posts';

    /**
     * Serve the feed, or hand the request to the front end when the site has no `posts`.
     *
     * @param  Request  $request  The feed request
     * @param  Closure(Request): Response  $next  The feed controller
     * @return Response The feed, or the front end's response for the URL
     */
    public function handle(Request $request, Closure $next): Response
    {
        // The request's site, resolved from the URL as the feed controller resolves it.
        // Site::current() always resolves (the matched site or the default).
        /** @var SiteObject $site */
        $site = Site::current();

        if ($this->postsEnabledFor($site)) {
            return $next($request);
        }

        // Answer exactly as the URL was answered before the route existed for this site
        return Router::toResponse($request, app(FrontendController::class)->index($request));
    }

    /**
     * Whether the `posts` collection exists and is enabled for the site.
     *
     * @param  SiteObject  $site  The request's site
     * @return bool True when the site has a `posts` feed
     */
    private function postsEnabledFor(SiteObject $site): bool
    {
        $collection = Collection::findByHandle(self::COLLECTION);

        if ($collection === null) {
            return false;
        }

        // `sites()` is untyped in the stubs; it returns the collection's site handles
        /** @var SupportCollection<int, string> $sites */
        $sites = $collection->sites();

        /** @var string $handle */
        $handle = $site->handle();

        return $sites->contains($handle);
    }
}
