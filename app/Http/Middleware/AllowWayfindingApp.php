<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Fruitcake\Cors\CorsService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the UAMS wayfinding app read the campus wayfinding endpoints from its own pages (#2466).
 *
 * The app shows its pages from an address on the phone, so its requests come from another origin
 * and the phone hides the answer unless the site names that address.
 *
 * Laravel's `cors` configuration has one list of origins for every path, and `api/*` answers any
 * origin by its default, which readers of the Find a Doc API may use. So these endpoints have a
 * rule of their own, and that configuration is not changed.
 */
final class AllowWayfindingApp
{
    /**
     * Name the app's address on an answer to it.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the stack.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('!/aether-campus-wayfinding/*')) {
            return $next($request);
        }

        // The app's address on Android, then on iPhone. No credentials: the answers are public.
        $cors = new CorsService([
            'allowedOrigins' => ['https://localhost', 'capacitor://localhost'],
            'allowedMethods' => ['GET'],
            'allowedHeaders' => ['*'],
            // Sent with a 429, for the app to know when to ask again
            'exposedHeaders' => ['Retry-After'],
        ]);

        return $cors->isPreflightRequest($request)
            ? $cors->handlePreflightRequest($request)
            : $cors->addActualRequestHeaders($next($request), $request);
    }
}
