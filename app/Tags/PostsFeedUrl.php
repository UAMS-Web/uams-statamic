<?php

declare(strict_types=1);

namespace App\Tags;

use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Tags\Tags;

/**
 * `{{ posts_feed_url }}`: the address of the current site's posts feed, for the page head's
 * `<link rel="alternate">` (#2592). Empty on a site with no published post, so no page
 * advertises an empty feed. `uams-web/aether-posts` serves the feed at `{site}/feed.xml`.
 */
final class PostsFeedUrl extends Tags
{
    /** @var string */
    protected static $handle = 'posts_feed_url';

    public function index(): string
    {
        // A checkout without content has no posts collection
        $collection = Collection::findByHandle('posts');
        if ($collection === null) {
            return '';
        }

        $site = Site::current();
        $posts = $collection->queryEntries()->where('site', $site->handle())->whereStatus('published');

        return $posts->count() > 0 ? rtrim($site->absoluteUrl(), '/').'/feed.xml' : '';
    }
}
