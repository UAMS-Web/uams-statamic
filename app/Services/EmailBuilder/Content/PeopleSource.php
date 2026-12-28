<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Content;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\URL;
use Statamic\Sites\Site;
use UAMSWeb\Aether\EmailBuilder\Content\ContentItem;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSelection;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSource;
use UAMSWeb\Aether\People\Lenses\LensGate;
use UAMSWeb\Aether\People\Lenses\PeopleLensRegistry;

/**
 * Lists people in a campaign, each linked to the profile the sending site shows (#2429).
 *
 * A person is one entry on the canonical site. Any other site shows that person only through
 * a people lens whose gate admits them there, such as `/provider/{slug}`, so a person with no
 * profile on the sending site is left out. {@see PublicEntry} leaves out anyone whose profile
 * a visitor could not open. People have no date, so nothing is listed until someone is picked.
 */
final readonly class PeopleSource implements ContentSource
{
    /**
     * The collection the people are entries of.
     */
    private const string COLLECTION = 'people';

    /**
     * Hold the people lenses and the public-entry rule.
     *
     * @param  PeopleLensRegistry  $lenses  Where each site shows a person.
     * @param  PublicEntry  $public  Whether a visitor may open a profile.
     */
    public function __construct(
        private PeopleLensRegistry $lenses,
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
        return [['handle' => 'picks', 'field' => [
            'type' => 'entries',
            'display' => 'Picks',
            'instructions' => 'Pick people with a profile on this site, in order. Nothing is listed until someone is picked.',
            'collections' => [self::COLLECTION],
            'max_items' => ItemText::MAX_ITEMS,
            'create' => false,
            // Every person is an entry of the canonical site
            'select_across_sites' => true,
        ]]];
    }

    #[\Override]
    public function select(array $values, Site $site): ContentSelection
    {
        $picks = ItemText::strings($values['picks'] ?? null);
        $items = array_values(array_filter(array_map(
            fn (string $id): ?ContentItem => $this->picked($id, $site),
            $picks,
        )));

        return new ContentSelection($items, \count($picks) - \count($items));
    }

    /**
     * A picked person as an item, or null when the sending site shows no public profile of them.
     *
     * @param  string  $id  The picked entry's identifier.
     * @param  Site  $site  The sending site.
     */
    private function picked(string $id, Site $site): ?ContentItem
    {
        $person = EntryFacade::find($id);
        if (! $person instanceof Entry || $person->collectionHandle() !== self::COLLECTION || ! $this->public->allows($person)) {
            return null;
        }

        $url = $this->profileUrl($person, $site);
        $name = ItemText::plain($person->value('title'));

        return $url === null || $name === '' ? null : new ContentItem($name, $url);
    }

    /**
     * Where the sending site shows a person: their own page there, else the first lens that admits them.
     *
     * @param  Entry  $person  The person.
     * @param  Site  $site  The sending site.
     */
    private function profileUrl(Entry $person, Site $site): ?string
    {
        /** @var string $handle */
        $handle = $site->handle();

        // A person who has opted out of a profile page has no address of their own
        $own = $person->in($handle);
        $url = $own instanceof Entry ? ItemText::webAddress($own->absoluteUrl()) : null;
        if ($url !== null) {
            return $url;
        }

        // A lens names a person by slug, so it has no address for one saved without
        $slug = $person->slug();
        if (! \is_string($slug)) {
            return null;
        }

        /** @var string $base */
        $base = $site->absoluteUrl();
        foreach ($this->lenses->activeOnSite($handle) as $lens) {
            // A lens with no gate admits everyone
            $gate = $lens->gate === null ? null : app($lens->gate);
            if ($gate instanceof LensGate && ! $gate->passes($person, $site)) {
                continue;
            }

            return ItemText::webAddress(URL::assemble($base, str_replace('{slug}', rawurlencode($slug), $lens->route)));
        }

        return null;
    }
}
