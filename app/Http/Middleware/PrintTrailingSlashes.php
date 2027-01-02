<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\TrailingSlash;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Statamic\Facades\URL;
use Statamic\Statamic;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Sends internal addresses with a trailing slash on public requests, as the
 * WordPress sites did (#2861).
 *
 * Pages and redirects are changed once they are built. The sitemap is streamed,
 * so Statamic's own setting is on while it is answered; nothing there looks a
 * page up by the current address.
 */
final class PrintTrailingSlashes
{
    /**
     * @param  Closure(Request): BaseResponse  $next
     */
    public function handle(Request $request, Closure $next): BaseResponse
    {
        if (! $request->isMethodCacheable() || Statamic::isCpRoute()) {
            return $next($request);
        }

        if (preg_match('/sitemap[^\/]*\.xml$/', $request->path()) === 1) {
            return $this->sitemap($request, $next);
        }

        $response = $next($request);

        if ($response instanceof RedirectResponse) {
            $response->setTargetUrl(TrailingSlash::address($response->getTargetUrl()));
        } elseif ($response instanceof Response && str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            // Setting the content would drop the view the response was made from.
            $original = $response->original;
            $response->setContent(TrailingSlash::page((string) $response->getContent()));
            $response->original = $original;
        }

        return $response;
    }

    /**
     * @param  Closure(Request): BaseResponse  $next
     */
    private function sitemap(Request $request, Closure $next): BaseResponse
    {
        $before = URL::isEnforcingTrailingSlashes();

        URL::enforceTrailingSlashes();

        try {
            return $next($request);
        } finally {
            URL::enforceTrailingSlashes($before);
        }
    }
}
