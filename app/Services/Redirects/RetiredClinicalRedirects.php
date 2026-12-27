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
use Statamic\Fields\Blueprint;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\Redirects\Services\MarketingRedirectStore;
use UAMSWeb\Aether\Redirects\Support\RedirectSource;
use UAMSWeb\Aether\Redirects\Support\RedirectStatus;

/**
 * Plans a `301` from each retired WordPress condition and treatment address to an
 * area of expertise (#159).
 *
 * Conditions and treatments have no page here, so their WordPress addresses would be
 * 404s. Each one goes to the first published area of expertise stored on the entry,
 * and the two archives, with every entry that has no published area, go to the
 * expertise index. The migration redirect generator writes nothing for these entries,
 * because it needs a new URL and these collections have no route.
 *
 * A rule targets the area's entry rather than its URL, so it follows the page when it
 * moves. `aether-redirects` consults the rules only for a request that would otherwise
 * be a 404, so a live page at one of these addresses always wins.
 */
class RetiredClinicalRedirects
{
    /**
     * The collection, and the blueprint in it, that an area of expertise has. Content
     * pages below an area share the collection and are not a target.
     */
    private const string EXPERTISE = 'clinical_expertise';

    /**
     * The one WordPress site with these post types. An entry's stamped URL can carry the
     * host its export was taken from instead.
     */
    private const string WORDPRESS_HOST = 'uamshealth.com';

    /**
     * @param  MarketingRedirectStore  $store  Reads the stored rules and appends the planned ones.
     */
    public function __construct(private readonly MarketingRedirectStore $store) {}

    /**
     * Plan the rules, writing nothing.
     *
     * Beside the rows to append, the plan counts the addresses that already have a rule, and
     * names the entries with no published area and those with no usable WordPress address.
     *
     * @return array{rows: list<array<string, mixed>>, existing: int, without_area: list<string>, without_address: list<string>}
     *
     * @throws RuntimeException When the expertise index is missing or unpublished.
     */
    public function plan(): array
    {
        $index = $this->expertiseIndexId();
        $taken = $this->storedSourceKeys();
        $rows = [];
        $existing = 0;
        $withoutArea = [];
        $withoutAddress = [];

        // Each retired collection, with the WordPress post type its entries came from, which is
        // also the first segment of the old address
        foreach (['clinical_conditions' => 'condition', 'clinical_services' => 'treatment'] as $collection => $postType) {
            // The archive, then every published entry
            $candidates = [['path' => "/{$postType}", 'slug' => null, 'target' => $index]];

            foreach ($this->publishedEntries($collection) as $entry) {
                /** @var string $entrySlug */
                $entrySlug = $entry->slug();
                $label = "{$collection}/{$entrySlug}";
                $slug = $this->wordPressSlug($entry, $postType);

                if ($slug === null) {
                    $withoutAddress[] = $label;

                    continue;
                }

                $area = $this->firstPublishedAreaId($entry);

                if ($area === null) {
                    $withoutArea[] = $label;
                }

                $candidates[] = ['path' => "/{$postType}/{$slug}", 'slug' => $slug, 'target' => $area ?? $index];
            }

            foreach ($candidates as $candidate) {
                $key = RedirectSource::collisionKey($candidate['path']);

                // An address that has a rule keeps it, so a second run adds nothing
                if (isset($taken[$key])) {
                    $existing++;

                    continue;
                }

                $taken[$key] = $key;
                $rows[] = $this->row($candidate['path'], $postType, $candidate['slug'], $candidate['target']);
            }
        }

        return [
            'rows' => $rows,
            'existing' => $existing,
            'without_area' => $withoutArea,
            'without_address' => $withoutAddress,
        ];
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
     * @param  string  $postType  The WordPress post type, `condition` or `treatment`.
     * @param  string|null  $slug  The condition's or treatment's slug, or null for the archive.
     * @param  string  $target  The id of the entry to send the visitor to.
     * @return array<string, mixed> The `redirect` row.
     */
    private function row(string $path, string $postType, ?string $slug, string $target): array
    {
        $parameters = [
            'utm_source' => self::WORDPRESS_HOST.$path,
            'utm_medium' => 'redirects',
            'utm_campaign' => 'redirects_404',
            'utm_content' => ($slug === null ? 'archive-' : 'single-').$postType,
        ];

        if ($slug !== null) {
            $parameters['utm_specs'] = $slug;
        }

        return [
            'id' => Str::uuid()->toString(),
            'type' => 'redirect',
            'enabled' => true,
            'status' => RedirectStatus::Approved->value,
            'source' => $path,
            'use_regex' => false,
            'target_type' => 'entry',
            'target_entry' => [$target],
            'target_query_string' => http_build_query($parameters),
            'response' => '301',
            // After a hand-written rule, which defaults to 30
            'order' => 40,
            'notes' => "Retired WordPress {$postType} address (#159).",
        ];
    }

    /**
     * The slug in an entry's WordPress address, or null when the entry has no address of
     * the expected shape (`/condition/<slug>/`), such as an unsaved `?p=` link.
     */
    private function wordPressSlug(Entry $entry, string $postType): ?string
    {
        $url = $entry->get('original_wordpress_url');
        $path = \is_string($url) ? parse_url($url, PHP_URL_PATH) : null;

        if (! \is_string($path) || preg_match("~^/{$postType}/([^/]+)/?$~D", $path, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * The first published area of expertise an entry lists, in its stored order.
     *
     * @return string|null The area's entry id, or null when the entry lists none.
     */
    private function firstPublishedAreaId(Entry $entry): ?string
    {
        foreach ((array) $entry->get(self::EXPERTISE) as $id) {
            if (! \is_string($id)) {
                continue;
            }

            $area = EntryFacade::find($id);

            if (! $area instanceof Entry || ! $area->published()) {
                continue;
            }

            // Entry::blueprint() is typed mixed in the stubs; narrow it before handle()
            /** @var Blueprint $blueprint */
            $blueprint = $area->blueprint();

            if ($blueprint->handle() === self::EXPERTISE) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The id of the page the areas of expertise are mounted on.
     *
     * @throws RuntimeException When there is no such page, or it is unpublished.
     */
    private function expertiseIndexId(): string
    {
        $collection = CollectionFacade::findByHandle(self::EXPERTISE);
        $mount = $collection instanceof EntriesCollection ? $collection->mount() : null;
        $id = $mount instanceof Entry && $mount->published() ? $mount->id() : null;

        return \is_string($id)
            ? $id
            : throw new RuntimeException('The areas of expertise are not mounted on a published page, so there is no index to redirect to.');
    }

    /**
     * The published entries of a collection, in slug order.
     *
     * @return Collection<int, Entry>
     */
    private function publishedEntries(string $collection): Collection
    {
        /** @var EntryQueryBuilder $query */
        $query = EntryFacade::query();

        /** @var Collection<int, Entry> $entries */
        $entries = $query
            ->where('collection', $collection)
            ->where('published', true)
            ->orderBy('slug')
            ->get();

        return $entries;
    }

    /**
     * The comparison keys of the literal sources that already have a rule, keyed by themselves.
     *
     * @return array<string, string>
     */
    private function storedSourceKeys(): array
    {
        $keys = [];

        foreach ($this->store->all() as $row) {
            $source = $row['source'] ?? null;

            // A pattern is not an address, and a literal rule is matched before any pattern
            if (\is_string($source) && ! ($row['use_regex'] ?? false)) {
                $key = RedirectSource::collisionKey($source);
                $keys[$key] = $key;
            }
        }

        return $keys;
    }
}
