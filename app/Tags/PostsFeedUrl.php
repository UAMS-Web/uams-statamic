<?php

declare(strict_types=1);

namespace App\Tags;

use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Sites\Site as SiteModel;
use Statamic\Stache\Query\EntryQueryBuilder;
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
        $site = Site::current();
        if ($collection === null || ! $site instanceof SiteModel) {
            return '';
        }

        /** @var EntryQueryBuilder $posts */
        $posts = $collection->queryEntries();
        $posts->where('site', $site->handle());
        $posts->whereStatus('published');

        $url = $site->absoluteUrl();

        return $posts->count() > 0 && \is_string($url) ? rtrim($url, '/').'/feed.xml' : '';
    }
}
