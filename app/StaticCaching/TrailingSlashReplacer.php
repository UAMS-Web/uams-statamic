<?php

declare(strict_types=1);

namespace App\StaticCaching;

use App\Support\TrailingSlash;
use Illuminate\Http\Response;
use Statamic\StaticCaching\Replacer;

/**
 * Stores a statically cached page with its trailing slashes
 * (UAMS-Web/uams-statamic#2861). A page the web server serves from the cache
 * never reaches the middleware that adds them.
 */
final class TrailingSlashReplacer implements Replacer
{
    public function prepareResponseToCache(Response $response, Response $initial): void
    {
        $content = (string) $response->getContent();

        if (str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')) {
            $response->setContent(TrailingSlash::page($content));
        }
    }

    public function replaceInCachedResponse(Response $response): void
    {
        // The stored page already has them.
    }
}
