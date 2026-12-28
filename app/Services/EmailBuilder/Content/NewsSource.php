<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Content;

use Illuminate\Support\Carbon;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Sites\Site;
use Statamic\Statamic;
use UAMSWeb\Aether\EmailBuilder\Content\ContentItem;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSelection;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSource;
use UAMSWebAetherPosts\Services\Posts\NewsSyndicationQueryService;

/**
 * Lists news posts in a campaign by the rules of the site's own news listings (#2429).
 *
 * A site shows its own posts and those syndicated from the News site, so a campaign lists
 * both, each linked to the address it is published at. The query is the news block's
 * ({@see NewsSyndicationQueryService}); {@see PublicEntry} then leaves out any post a
 * visitor could not open, a password-protected one included.
 */
final readonly class NewsSource implements ContentSource
{
    /**
     * The collection the posts are entries of.
     */
    private const string COLLECTION = 'posts';

    /**
     * How many posts are read at a time while looking for enough that may be listed.
     */
    private const int BATCH = 20;

    /**
     * The last batch read, counted from 0, so 200 posts at most are read for one set.
     */
    private const int LAST_BATCH = 9;

    /**
     * Hold the site's news query and the public-entry rule.
     *
     * @param  NewsSyndicationQueryService  $news  The query behind the site's news listings.
     * @param  PublicEntry  $public  Whether a visitor may open a post.
     */
    public function __construct(
        private NewsSyndicationQueryService $news,
        private PublicEntry $public,
    ) {}

    #[\Override]
    public function available(): bool
    {
        return true;
    }

    #[\Override]
    public function fields(): array
    {
        return [
            ['handle' => 'picks', 'field' => [
                'type' => 'entries',
                'display' => 'Picks',
                'instructions' => 'Pick posts of this site or the News site, in order. Leave empty to list the newest.',
                'collections' => [self::COLLECTION],
                'max_items' => ItemText::MAX_ITEMS,
                'create' => false,
                // The News site's posts are entries of another site
                'select_across_sites' => true,
            ]],
            ['handle' => 'source_sites', 'field' => [
                'type' => 'checkboxes',
                'display' => 'Source Sites',
                'instructions' => 'With nothing picked, which posts to list the newest of. Defaults to this site.',
                'options' => [
                    NewsSyndicationQueryService::SOURCE_CURRENT => 'This site',
                    NewsSyndicationQueryService::NEWS_SITE => 'News site',
                ],
                'default' => [NewsSyndicationQueryService::SOURCE_CURRENT],
            ]],
            ['handle' => 'categories', 'field' => [
                'type' => 'entries',
                'display' => 'Categories',
                'instructions' => 'With nothing picked, list only what is in these, or in a category under them.',
                'collections' => ['post_categories'],
                'create' => false,
                'select_across_sites' => true,
            ]],
        ];
    }

    #[\Override]
    public function select(array $values, Site $site): ContentSelection
    {
        /** @var string $handle */
        $handle = $site->handle();

        $picks = ItemText::strings($values['picks'] ?? null);
        if ($picks === []) {
            return new ContentSelection($this->newest($values, $handle));
        }

        $items = array_values(array_filter(array_map(
            fn (string $id): ?ContentItem => $this->picked($id, $handle),
            $picks,
        )));

        return new ContentSelection($items, \count($picks) - \count($items));
    }

    /**
     * A picked post as an item, or null when the sending site does not show it.
     *
     * @param  string  $id  The picked entry's identifier.
     * @param  string  $site  The sending site's handle.
     */
    private function picked(string $id, string $site): ?ContentItem
    {
        $entry = EntryFacade::find($id);
        if (! $entry instanceof Entry || $entry->collectionHandle() !== self::COLLECTION) {
            return null;
        }

        // Prefer the site's own copy; otherwise only the News site's posts are shown here
        $shown = $entry->in($site) ?? $entry->in(NewsSyndicationQueryService::NEWS_SITE);

        return $shown instanceof Entry ? $this->item($shown) : null;
    }

    /**
     * The newest posts the sending site shows, from the chosen source sites and categories.
     *
     * @param  array<string, mixed>  $values  The set's values.
     * @param  string  $site  The sending site's handle.
     * @return list<ContentItem>
     */
    private function newest(array $values, string $site): array
    {
        // The query service reads no choice as the News site; a campaign's default is its own site
        $sources = ItemText::strings($values['source_sites'] ?? null);
        $sites = $this->news->resolveSiteHandles($sources === [] ? [NewsSyndicationQueryService::SOURCE_CURRENT] : $sources, $site);
        $categories = ItemText::strings($values['categories'] ?? null);
        $limit = ItemText::limit($values['limit'] ?? null);

        // Read on past any post that may not be listed, so it does not cost the email an item
        $items = [];
        foreach (range(0, self::LAST_BATCH) as $batch) {
            $posts = $this->news->query($sites, $categories, self::BATCH, $batch * self::BATCH);
            foreach ($posts as $post) {
                $item = $this->item($post);
                if ($item instanceof ContentItem) {
                    $items[] = $item;
                }
            }

            // A short batch is the last one there is
            if (\count($items) >= $limit || $posts->count() < self::BATCH) {
                break;
            }
        }

        return \array_slice($items, 0, $limit);
    }

    /**
     * A post as an item, or null when a visitor could not open it.
     *
     * @param  Entry  $post  The post, on the site that publishes it.
     */
    private function item(Entry $post): ?ContentItem
    {
        $url = $this->public->allows($post) ? ItemText::webAddress($post->absoluteUrl()) : null;
        $title = ItemText::plain($post->value('title'));
        if ($url === null || $title === '') {
            return null;
        }

        // A post is dated to the minute, in UTC; readers go by the day in the site's own timezone.
        // The collection is dated, so Statamic always answers with a date.
        /** @var Carbon $date */
        $date = $post->date();

        return new ContentItem(
            $title,
            $url,
            ItemText::summary($post->value('excerpt')),
            $date->copy()->setTimezone(Statamic::displayTimezone())->format('F j, Y'),
        );
    }
}
