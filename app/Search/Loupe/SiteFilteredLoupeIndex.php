<?php

declare(strict_types=1);

namespace App\Search\Loupe;

use App\Providers\SearchServiceProvider;
use App\Search\SearchVocabulary;
use Daun\StatamicLoupe\Loupe\Index;
use Illuminate\Support\Collection;
use Loupe\Loupe\Configuration;
use Loupe\Loupe\SearchParameters;
use Statamic\Contracts\Query\ContainsQueryableValues;
use Statamic\Contracts\Search\Searchable;

/**
 * A `loupe` search index that stores each document's site and hands Loupe the site filter (#646).
 *
 * This index stores each document's site as a Loupe filterable attribute, and
 * {@see SiteFilteredLoupeQuery} hands the query's site constraint to Loupe as a filter. The
 * stored site is also what Statamic's own `site` filter reads on a hit returned without its
 * entry ({@see ContainsQueryableValues::getQueryableValue()}), so the two filters agree.
 *
 * Handing the filter to Loupe does not get past `max_total_hits`. Loupe limits each search
 * word's matching documents to the cap before it applies the filter, so a site-scoped search
 * for a word that matches more documents across all sites than the cap shows only those of the
 * site's matches that survived the cap (#511).
 *
 * The site is stored under {@see SITE_ATTRIBUTE} rather than as a searchable field, so a query
 * never matches a site handle.
 *
 * Bound in place of the add-on's index in {@see SearchServiceProvider}, so every
 * index on the `loupe` driver is one of these.
 */
class SiteFilteredLoupeIndex extends Index
{
    /**
     * The Loupe attribute each document's site handle is stored under.
     */
    public const string SITE_ATTRIBUTE = 'site';

    /**
     * The share of its score a hit found only by a synonym keeps, so that an entry using the
     * reader's own words comes first among equal matches (#414).
     *
     * Loupe lowers the score of a phrase found in a later field a little for each of its words, so
     * a long phrase in the text scores well under a full match: "ear, nose and throat" about 0.92.
     * The share is set below that.
     */
    public const float SYNONYM_WEIGHT = 0.85;

    /**
     * Run the search through the query builder that passes the site filter to Loupe.
     *
     * @param  string  $query  The search phrase.
     */
    #[\Override]
    public function search($query): SiteFilteredLoupeQuery
    {
        $builder = new SiteFilteredLoupeQuery($this);
        $builder->query($query);

        return $builder;
    }

    /**
     * The add-on's configuration, with the site attribute filterable.
     */
    #[\Override]
    public function configuration(): Configuration
    {
        if ($this->configuration instanceof Configuration) {
            return $this->configuration;
        }

        return $this->configuration = parent::configuration()->withFilterableAttributes([self::SITE_ATTRIBUTE]);
    }

    /**
     * The indexed fields of a searchable, with its site handle added.
     *
     * A searchable that reports no site handle is stored without one, so a site-filtered search
     * leaves it out, as Statamic's own `site` filter would.
     *
     * @param  Searchable  $searchable  The item being indexed.
     * @return array<string, mixed>
     */
    #[\Override]
    public function fields(Searchable $searchable): array
    {
        /** @var array<string, mixed> $fields */
        $fields = parent::fields($searchable);

        $site = $searchable instanceof ContainsQueryableValues ? $searchable->getQueryableValue('site') : null;

        if (\is_string($site)) {
            $fields[self::SITE_ATTRIBUTE] = $site;
        }

        return $fields;
    }

    /**
     * Look up a query, limited to the documents of the given sites, with the site's stop words
     * left out and its synonyms added (#414).
     *
     * A query that holds a term of a synonym group is looked up twice: as typed, and with the
     * group's other terms in place of the one typed. A document both lookups find keeps its better
     * score and the highlights of the words typed.
     *
     * @param  string  $query  The search phrase.
     * @param  list<string>|null  $sites  The site handles to keep, or null for every site.
     * @return Collection<int, array<string, mixed>> The hits, best first when synonyms were added.
     */
    public function lookupInSites(string $query, ?array $sites): Collection
    {
        // No site can match an empty list, and Loupe cannot parse `IN ()`
        if ($sites === []) {
            return collect();
        }

        $prepared = resolve(SearchVocabulary::class)->prepare($query, $this->configuration()->getMaxQueryTokens());
        $hits = $this->lookupPhrase($prepared->query, $sites);

        if ($prepared->synonyms === null) {
            return $hits->values();
        }

        $merged = $hits->all();

        foreach (self::weighSynonymHits($this->lookupPhrase($prepared->synonyms, $sites), $prepared->isOneTerm) as $reference => $hit) {
            $typed = $merged[$reference] ?? null;

            if ($typed === null) {
                $merged[$reference] = $hit;
            } elseif (self::rankingScore($hit) > self::rankingScore($typed)) {
                $merged[$reference] = self::withRankingScore($typed, self::rankingScore($hit));
            }
        }

        // Statamic reads the hits by position when it returns them without their entries
        return collect($merged)->sortByDesc(self::rankingScore(...))->values();
    }

    /**
     * Lower the scores of the hits a synonym lookup found.
     *
     * Loupe scores a hit by the share of the phrase's words it holds, so an entry named for one
     * term of a long group scores low although it answers the whole search. When the reader typed
     * one term and nothing else, the scores are therefore measured from the best hit.
     *
     * @param  Collection<string, array<string, mixed>>  $hits  The hits of the synonym lookup.
     * @param  bool  $isOneTerm  Whether the reader typed one term of a group and nothing else.
     * @return Collection<string, array<string, mixed>>
     */
    private static function weighSynonymHits(Collection $hits, bool $isOneTerm): Collection
    {
        $best = $isOneTerm ? $hits->map(self::rankingScore(...))->max() : null;
        $weight = \is_float($best) && $best > 0.0 ? self::SYNONYM_WEIGHT / $best : self::SYNONYM_WEIGHT;

        return $hits->map(fn (array $hit): array => self::withRankingScore($hit, self::rankingScore($hit) * $weight));
    }

    /**
     * A hit's ranking score.
     *
     * @param  array<string, mixed>  $hit  A hit of a lookup.
     */
    private static function rankingScore(array $hit): float
    {
        // Loupe sets `_rankingScore` as a float on every hit, since the search asks for it, so the
        // cast changes nothing and the 0.0 fallback is never read; it only narrows the type.
        // owner: @joshdaugherty, review: 2027-01-26
        // @pest-mutate-ignore: RemoveDoubleCast, DecrementFloat, IncrementFloat
        return is_numeric($hit['_rankingScore'] ?? null) ? (float) $hit['_rankingScore'] : 0.0;
    }

    /**
     * A hit with the given ranking score, and the whole-number score Statamic sorts by.
     *
     * @param  array<string, mixed>  $hit  A hit of a lookup.
     * @return array<string, mixed>
     */
    private static function withRankingScore(array $hit, float $score): array
    {
        return [...$hit, '_rankingScore' => $score, 'search_score' => floor($score * 100)];
    }

    /**
     * Look up one phrase as it stands, limited to the documents of the given sites.
     *
     * The add-on's `lookup()` builds its search parameters inline, so this repeats them with the
     * filter added. It mirrors `Daun\StatamicLoupe\Loupe\Index::lookup()` in `daun/statamic-loupe`
     * 4.2.0 (`f0b6f70f`), less its `array_unique()` on the attributes to highlight: Loupe sorts that
     * list and tests it with `in_array()`, so a repeat or a gap in its keys changes nothing.
     *
     * @param  string  $query  The search phrase.
     * @param  non-empty-list<string>|null  $sites  The site handles to keep, or null for every site.
     * @return Collection<string, array<string, mixed>> The hits by reference, best first.
     */
    private function lookupPhrase(string $query, ?array $sites): Collection
    {
        $highlightTags = $this->configStrings('highlight_tags');

        if (\count($highlightTags) !== 2) {
            throw $this->invalidSetting('highlight_tags', 'an opening and a closing tag');
        }

        $parameters = SearchParameters::create()
            ->withQuery($query)
            ->withMatchingStrategy($this->matchingStrategy())
            ->withHitsPerPage($this->hitsPerPage())
            ->withShowRankingScore(true)
            ->withRankingScoreThreshold($this->configNumber('ranking_score_threshold'))
            ->withAttributesToHighlight(
                [...$this->configStrings('highlight_attributes'), ...array_keys($this->snippetAttributes())],
                $highlightTags[0],
                $highlightTags[1]
            )
            ->withAttributesToCrop(
                $this->snippetAttributes(),
                (int) $this->configNumber('snippet_length'),
                $this->configString('snippet_marker'),
                (int) $this->configNumber('snippet_max_fragments')
            );

        if ($sites !== null) {
            $parameters = $parameters->withFilter(self::siteFilter($sites));
        }

        $result = $this->client()->search($parameters);

        $primaryKey = $this->configuration()->getPrimaryKey();

        $hits = [];

        foreach ($result->getHits() as $hit) {
            $reference = $hit[$primaryKey];

            // A searchable's reference is always a string, so this only narrows the type
            if (\is_string($reference)) {
                $hits[$reference] = self::withRankingScore([...$hit, 'reference' => $reference], self::rankingScore($hit));
            }
        }

        return collect($hits);
    }

    /**
     * One setting of this index, after the add-on's defaults are merged in.
     *
     * @param  string  $key  The config key.
     */
    private function setting(string $key): mixed
    {
        $config = $this->config();

        return \is_array($config) ? ($config[$key] ?? null) : null;
    }

    /**
     * The error for a setting that does not hold what the search needs, naming the index.
     *
     * @param  string  $key  The config key.
     * @param  string  $expected  What the setting must hold.
     */
    private function invalidSetting(string $key, string $expected): \UnexpectedValueException
    {
        $name = $this->name();

        return new \UnexpectedValueException(\sprintf(
            'Search index [%s] setting [%s] must hold %s.',
            \is_string($name) ? $name : '?',
            $key,
            $expected
        ));
    }

    /**
     * A numeric setting of this index.
     *
     * @param  string  $key  The config key.
     */
    private function configNumber(string $key): int|float
    {
        $value = $this->setting($key);

        if (! is_numeric($value)) {
            throw $this->invalidSetting($key, 'a number');
        }

        // `- 0` gives the same number as `+ 0`; either turns a numeric string into a number.
        // @pest-mutate-ignore: PlusToMinus
        return $value + 0;
    }

    /**
     * A string setting of this index.
     *
     * @param  string  $key  The config key.
     */
    private function configString(string $key): string
    {
        $value = $this->setting($key);

        if (! \is_string($value)) {
            throw $this->invalidSetting($key, 'a string');
        }

        return $value;
    }

    /**
     * A list-of-strings setting of this index; absent reads as empty.
     *
     * @param  string  $key  The config key.
     * @return list<string>
     */
    private function configStrings(string $key): array
    {
        $value = $this->setting($key) ?? [];

        if (! \is_array($value) || array_filter($value, \is_string(...)) !== $value) {
            throw $this->invalidSetting($key, 'a list of strings');
        }

        return array_values($value);
    }

    /**
     * The Loupe filter that keeps documents of the given sites.
     *
     * @param  non-empty-list<string>  $sites  The site handles to keep.
     */
    public static function siteFilter(array $sites): string
    {
        return \sprintf(
            '%s IN (%s)',
            self::SITE_ATTRIBUTE,
            implode(', ', array_map(SearchParameters::escapeFilterValue(...), $sites))
        );
    }
}
