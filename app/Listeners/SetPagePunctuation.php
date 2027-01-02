<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Support\Typography\PagePunctuation;
use Statamic\Events\ResponseCreated;

/**
 * Prints a page's quotes, dashes and ellipses as WordPress does (#2859).
 *
 * `ResponseCreated` fires before the page cache stores the page, so a cached page is
 * read once. The stored content stays as it was typed.
 */
class SetPagePunctuation
{
    /**
     * Handle the ResponseCreated event.
     *
     * @param  ResponseCreated  $event  The response and the data it was rendered from
     */
    public function handle(ResponseCreated $event): void
    {
        $response = $event->response;
        $content = $response->getContent();
        $type = (string) $response->headers->get('Content-Type', 'text/html');

        if (! is_string($content) || $content === '' || ! str_starts_with($type, 'text/html')) {
            return;
        }

        /** @var array<string, bool> $places */
        $places = config('typography.punctuation', []);

        $response->setContent(new PagePunctuation($places)->set($content));
    }
}
