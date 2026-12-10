<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\SchemaTemplates\SchemaJsonLdOutputCache;
use Closure;
use Illuminate\Http\Request;
use Statamic\StaticCaching\Middleware\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a page whose JSON-LD was left out out of Statamic's static cache (#1927).
 *
 * When no JSON-LD payload exists yet and another request holds the rebuild
 * lock, {@see SchemaJsonLdOutputCache::remember()} renders the page without
 * JSON-LD and sets {@see SchemaJsonLdOutputCache::LEFT_OUT_ATTRIBUTE} on the
 * request. This middleware runs inside Statamic's {@see Cache} middleware and
 * adds `X-Statamic-Uncacheable` to that response, which the static cache reads
 * as "do not store". Without it, the half strategy keeps serving the page
 * without JSON-LD until its URL is invalidated (its entry is saved) or the
 * static cache is cleared, since the half strategy sets no expiry.
 */
final class MarkLeftOutSchemaUncacheable
{
    /**
     * Add the uncacheable header when the page's JSON-LD was left out.
     *
     * @param  Request  $request  The incoming frontend request
     * @param  Closure(Request): Response  $next  The rest of the pipeline
     * @return Response The response, with `X-Statamic-Uncacheable` when the JSON-LD was left out
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Render the page; the JSON-LD tag marks the request if it left the payload out
        $response = $next($request);

        // Tell the static cache not to store a page rendered without its JSON-LD
        if ($request->attributes->get(SchemaJsonLdOutputCache::LEFT_OUT_ATTRIBUTE) === true) {
            $response->headers->set('X-Statamic-Uncacheable', 'true');
        }

        return $response;
    }
}
