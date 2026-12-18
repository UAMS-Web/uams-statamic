<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Statamic\StaticCaching\Cacher;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Reports the page cache mode that applied to a front-end request in an
 * `X-Page-Cache` response header, so a probe can read it without shell access
 * (#2142).
 *
 * The value is one of three words and nothing else, so the header names no
 * host, path, version or other server detail:
 *
 * - `off`: no static caching strategy is configured.
 * - `on`: the response came from the page cache, or was stored in it.
 * - `bypassed`: a strategy is configured, but this response was neither served
 *   from the page cache nor stored in it (a signed-in visitor, a draft, a
 *   non-GET request, an excluded URL).
 *
 * It wraps Statamic's own cache middleware, so a page the web server serves
 * straight from disk under the `full` strategy never reaches it and carries no
 * header.
 */
final class ReportPageCacheMode
{
    /**
     * The response header the mode is reported in.
     */
    public const string HEADER = 'X-Page-Cache';

    /**
     * Response headers Statamic reads as "do not cache this page".
     *
     * @var list<string>
     */
    private const array UNCACHEABLE_HEADERS = [
        'X-Statamic-Draft',
        'X-Statamic-Private',
        'X-Statamic-Protected',
        'X-Statamic-Uncacheable',
    ];

    /**
     * Add the page cache mode to the response.
     *
     * @param  Closure(Request): SymfonyResponse  $next
     */
    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $response = $next($request);

        $response->headers->set(self::HEADER, $this->mode($request, $response));

        return $response;
    }

    /**
     * The mode that applied to this request.
     *
     * @return 'on'|'off'|'bypassed'
     */
    private function mode(Request $request, SymfonyResponse $response): string
    {
        // No strategy, no page cache (the same test Statamic's provider uses)
        if (! Config::get('statamic.static_caching.strategy')) {
            return 'off';
        }

        // Served from the page cache
        if ($response instanceof Response && $response->wasStaticallyCached()) {
            return 'on';
        }

        // Statamic stores only GET responses without an uncacheable marker
        if (! $request->isMethod('GET')) {
            return 'bypassed';
        }

        foreach (self::UNCACHEABLE_HEADERS as $header) {
            if ($response->headers->has($header)) {
                return 'bypassed';
            }
        }

        // Anything else counts as cached only if Statamic stored it
        return app(Cacher::class)->hasCachedPage($request) ? 'on' : 'bypassed';
    }
}
