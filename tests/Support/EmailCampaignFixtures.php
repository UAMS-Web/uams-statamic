<?php

declare(strict_types=1);

namespace Tests\Support;

use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site as SiteFacade;
use Statamic\Sites\Site;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSelection;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSource;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;

/**
 * What the email content source tests share: sites, entries, and a compiled campaign.
 */
final class EmailCampaignFixtures
{
    /**
     * Configure a canonical site, the News site, and a site that sends campaigns.
     */
    public static function sites(): void
    {
        SiteFacade::setSites([
            'default' => ['name' => 'Kirk Health', 'url' => 'http://localhost/', 'locale' => 'en_US'],
            'news' => ['name' => 'Uhura News', 'url' => 'http://localhost/news/', 'locale' => 'en_US'],
            'spock' => ['name' => 'Spock College', 'url' => 'http://localhost/spock/', 'locale' => 'en_US'],
            'sulu' => ['name' => 'Sulu Program', 'url' => 'http://localhost/sulu/', 'locale' => 'en_US'],
        ]);
    }

    /**
     * A configured site.
     */
    public static function site(string $handle): Site
    {
        return mustBe(Site::class, SiteFacade::get($handle), "the {$handle} site");
    }

    /**
     * Save a collection on some sites, dated as the shipped `posts` collection when asked.
     *
     * @param  list<string>  $sites  The sites' handles.
     */
    public static function collection(string $handle, array $sites, ?string $route = null, bool $dated = false): void
    {
        $collection = mustBe(StatamicCollection::class, Collection::make($handle), "the {$handle} collection");
        $collection->sites($sites);
        if ($route !== null) {
            $collection->routes($route);
        }

        if ($dated) {
            $collection->dated(true);
            $collection->futureDateBehavior('private');
            $collection->pastDateBehavior('public');
        }

        $collection->save();
    }

    /**
     * Save an entry without the listeners that would rewrite it.
     *
     * @param  array<string, mixed>  $data  The entry's data; `published` is read as its state.
     * @param  ?string  $date  The entry's date, for a dated collection.
     */
    public static function entry(string $collection, string $site, string $slug, array $data = [], ?string $date = null): string
    {
        $id = "email-{$collection}-{$site}-{$slug}";
        $entry = mustBe(Entry::class, EntryFacade::make(), 'a new entry');
        $entry->id($id);
        $entry->collection($collection);
        $entry->locale($site);
        $entry->slug($slug);
        $entry->published((bool) ($data['published'] ?? true));
        unset($data['published']);
        $entry->data(['title' => ucwords(str_replace('-', ' ', $slug)), ...$data]);
        if ($date !== null) {
            $entry->date($date);
        }

        $entry->saveQuietly();

        return $id;
    }

    /**
     * The source the host registered for a content set.
     */
    public static function source(string $set): ContentSource
    {
        return mustBe(ContentSource::class, app(ContentSources::class)->find($set), "the source of {$set}");
    }

    /**
     * What a content set lists for a site.
     *
     * @param  array<string, mixed>  $values  The set's values.
     */
    public static function select(string $set, string $site, array $values = []): ContentSelection
    {
        return self::source($set)->select($values, self::site($site));
    }

    /**
     * The addresses a content set lists for a site, in order.
     *
     * @param  array<string, mixed>  $values  The set's values.
     * @return list<string>
     */
    public static function urls(string $set, string $site, array $values = []): array
    {
        return array_column(self::select($set, $site, $values)->items, 'url');
    }

    /**
     * The HTML of a saved campaign holding one content set, compiled as a send compiles it.
     *
     * @param  array<string, mixed>  $values  The set's values.
     */
    public static function compile(string $set, string $site, array $values = []): string
    {
        // The add-on makes its collection once, on the sites configured then, so resolve it again
        app()->forgetInstance(CollectionRepository::class);
        Collection::clearResolvedInstance(CollectionRepository::class);

        $campaign = mustBe(Entry::class, EntryFacade::make(), 'a new campaign');
        $campaign->id('email-campaign-'.$site);
        $campaign->collection('campaigns');
        $campaign->blueprint('newsletter');
        $campaign->locale($site);
        $campaign->slug('bridge-report');
        $campaign->data(['title' => 'Bridge report', 'subject' => 'Bridge report', 'email_builder' => [
            ['type' => 'set', 'attrs' => ['id' => 'one', 'values' => ['type' => $set, ...$values]]],
        ]]);

        return app(CampaignCompiler::class)->compile($campaign)->html->html;
    }
}
