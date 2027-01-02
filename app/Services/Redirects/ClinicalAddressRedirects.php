<?php

declare(strict_types=1);

namespace App\Services\Redirects;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use Statamic\Entries\Collection as EntriesCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\URL;
use Statamic\Sites\Site as SiteInstance;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\People\Http\Controllers\PeopleLensController;
use UAMSWeb\Aether\People\Lenses\LensDescriptor;
use UAMSWeb\Aether\People\Lenses\LensGate;
use UAMSWeb\Aether\People\Lenses\PeopleLensRegistry;
use UAMSWeb\Aether\Redirects\Services\MarketingRedirectStore;
use UAMSWeb\Aether\Redirects\Support\RedirectSource;
use UAMSWeb\Aether\Redirects\Support\RedirectStatus;

/**
 * Plans a `301` from each WordPress provider address to the person's clinical profile,
 * and from the three WordPress clinical lists to theirs (#2774).
 *
 * The migration redirect generator sends an entry's old address to the entry's own URL.
 * For a person that is the university profile, and the lists are not imported entries, so
 * it writes nothing for them. A person without a clinical profile gets no rule here, which
 * leaves the address to that generator. It skips an address that has a rule, so this one
 * runs first.
 */
class ClinicalAddressRedirects
{
    /**
     * The site the clinical profiles and lists are on.
     */
    private const string SITE = 'health';

    /**
     * The people lens that renders a clinical profile.
     */
    private const string LENS = 'provider';

    /**
     * Each list's WordPress path, with the collection mounted on the page that replaces it.
     */
    private const array LISTS = [
        '/provider' => 'people',
        '/location' => 'clinical_locations',
        '/clinical-resource' => 'clinical_resources',
    ];

    /**
     * @param  MarketingRedirectStore  $store  Appends the planned rules.
     * @param  StoredRedirectSources  $sources  Names the addresses that already have a rule.
     * @param  PeopleLensRegistry  $lenses  Holds the address and the gate of a clinical profile.
     * @param  PeopleLensController  $profiles  Decides whether a person's profile is public.
     */
    public function __construct(
        private readonly MarketingRedirectStore $store,
        private readonly StoredRedirectSources $sources,
        private readonly PeopleLensRegistry $lenses,
        private readonly PeopleLensController $profiles,
    ) {}

    /**
     * Plan the rules, writing nothing.
     *
     * Beside the rows to append, the plan counts the addresses that already have a rule and
     * the people who have a provider address and no clinical profile.
     *
     * @return array{rows: list<array<string, mixed>>, existing: int, without_profile: int}
     *
     * @throws RuntimeException When a list has no published page, or the site has no clinical profiles.
     */
    public function plan(): array
    {
        $candidates = [];

        foreach (self::LISTS as $path => $collection) {
            $candidates[] = [
                'path' => $path,
                'target' => ['target_type' => 'entry', 'target_entry' => [$this->listPageId($collection)]],
                'notes' => 'WordPress clinical list address (#2774).',
            ];
        }

        /** @var SiteInstance|null $site */
        $site = Site::get(self::SITE);
        $lens = $this->lenses->get(self::LENS);

        if (! $site instanceof SiteInstance || ! $lens instanceof LensDescriptor || ! $lens->activeOnSite(self::SITE)) {
            throw new RuntimeException('The health site has no clinical profiles, so there is nothing to redirect a provider address to.');
        }

        $withoutProfile = 0;

        foreach ($this->people() as $person) {
            $path = $this->providerPath($person);

            if ($path === null) {
                continue;
            }

            if (! $this->hasProfile($person, $lens, $site)) {
                $withoutProfile++;

                continue;
            }

            $candidates[] = [
                'path' => $path,
                // Relative to the root site. An absolute address would send a visitor back to the
                // same page if the person's profile were later withdrawn
                'target' => ['target_type' => 'url', 'target_url' => $this->profileUrl($person, $lens, $site)],
                'notes' => 'WordPress provider address (#2774).',
            ];
        }

        $taken = $this->sources->keys();
        $rows = [];
        $existing = 0;

        foreach ($candidates as $candidate) {
            $key = RedirectSource::collisionKey($candidate['path']);

            // An address that has a rule keeps it, so a second run adds nothing
            if (isset($taken[$key])) {
                $existing++;

                continue;
            }

            $taken[$key] = $key;
            $rows[] = $this->row($candidate['path'], $candidate['target'], $candidate['notes']);
        }

        return ['rows' => $rows, 'existing' => $existing, 'without_profile' => $withoutProfile];
    }

    /**
     * Append planned rules to the `redirects` global.
     *
     * @param  list<array<string, mixed>>  $rows  The rows {@see plan()} returned.
     */
    public function write(array $rows): void
    {
        $this->store->appendMany($rows);
    }

    /**
     * One stored redirect rule, approved so that it serves at once.
     *
     * @param  string  $path  The old address's path.
     * @param  array<string, mixed>  $target  The rule's target fields.
     * @param  string  $notes  Where the rule came from.
     * @return array<string, mixed> The `redirect` row.
     */
    private function row(string $path, array $target, string $notes): array
    {
        return [
            'id' => Str::uuid()->toString(),
            'type' => 'redirect',
            'enabled' => true,
            'status' => RedirectStatus::Approved->value,
            'source' => $path,
            'use_regex' => false,
            ...$target,
            'response' => '301',
            // After a hand-written rule, which defaults to 30
            'order' => 40,
            'notes' => $notes,
        ];
    }

    /**
     * The id of the page a collection is mounted on.
     *
     * @throws RuntimeException When there is no such page, or it is unpublished.
     */
    private function listPageId(string $handle): string
    {
        $collection = CollectionFacade::findByHandle($handle);
        $mount = $collection instanceof EntriesCollection ? $collection->mount() : null;
        $id = $mount instanceof Entry && $mount->published() ? $mount->id() : null;

        return \is_string($id)
            ? $id
            : throw new RuntimeException("The `{$handle}` collection is not mounted on a published page, so there is no list to redirect to.");
    }

    /**
     * The people whose stamped address mentions the provider path, in slug order.
     *
     * @return Collection<int, Entry>
     */
    private function people(): Collection
    {
        /** @var EntryQueryBuilder $query */
        $query = EntryFacade::query();
        $query->where('collection', 'people');
        $query->where('original_wordpress_url', 'like', '%/provider/%');
        $query->orderBy('slug');

        /** @var Collection<int, Entry> $people */
        $people = $query->get();

        return $people;
    }

    /**
     * The path of a person's WordPress provider address, or null when the stamped address has
     * another shape. The host is not read: it can be the one an export was taken from.
     */
    private function providerPath(Entry $person): ?string
    {
        $url = $person->get('original_wordpress_url');
        $path = \is_string($url) ? parse_url($url, PHP_URL_PATH) : null;

        return \is_string($path) && preg_match('~^(/provider/[^/]+)/?$~D', $path, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * Whether the person's clinical profile answers a visitor, by the checks its route makes.
     */
    private function hasProfile(Entry $person, LensDescriptor $lens, SiteInstance $site): bool
    {
        if (! $this->profiles->isPubliclyRenderable($person)) {
            return false;
        }

        $gate = $lens->gate === null ? null : app($lens->gate);

        return ! $gate instanceof LensGate || $gate->passes($person, $site);
    }

    /**
     * The address of a person's clinical profile, from the host root.
     */
    private function profileUrl(Entry $person, LensDescriptor $lens, SiteInstance $site): string
    {
        /** @var string $slug */
        $slug = $person->slug();
        /** @var string $siteUrl */
        $siteUrl = $site->url();

        return rtrim(URL::makeRelative($siteUrl), '/').'/'.str_replace('{slug}', rawurlencode($slug), $lens->route);
    }
}
