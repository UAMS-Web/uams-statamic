<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\SchemaTemplates\SchemaJsonLdOutputCache;
use Closure;
use Illuminate\Http\Request;
use Statamic\StaticCaching\Middleware\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps pages without current JSON-LD out of Statamic's static cache.
 *
 * {@see SchemaJsonLdOutputCache::remember()} marks the request when it serves
 * a previous payload (#1930) or leaves the payload out during a rebuild
 * (#1927). This middleware runs inside Statamic's {@see Cache} middleware so
 * the header is present before Statamic decides whether to store the page.
 */
final class MarkIncompleteSchemaUncacheable
{
    /**
     * Add the uncacheable header when the page lacks current JSON-LD.
     *
     * @param  Request  $request  The incoming frontend request
     * @param  Closure(Request): Response  $next  The rest of the pipeline
     * @return Response The response, with `X-Statamic-Uncacheable` when needed
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->attributes->get(SchemaJsonLdOutputCache::INCOMPLETE_ATTRIBUTE) === true) {
            $response->headers->set('X-Statamic-Uncacheable', 'true');
        }

        return $response;
    }
}
