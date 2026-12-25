<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

/**
 * Walk all content and emit one record per link occurrence, with its precise location and kind.
 *
 * The walk is modelled on App\Support\References\EntryReferenceRepointer, which already traverses
 * entries, global-set localizations and terms arbitrarily deep. Two things differ deliberately.
 *
 * It is FIELDTYPE-DRIVEN rather than string-driven: the repointer can safely inspect every string
 * because it matches whole entry ids, while a link inventory that scraped every string would emit
 * permanent false positives out of this repository's 34 `code` fields and its schema-template
 * JSON. Extraction therefore happens only where a fieldtype actually carries links.
 *
 * And it records the PATH to each value, not just the top-level field. With 97 replicator fields
 * in this repository, `field: page_builder` is not a location an editor can act on.
 *
 * This slice performs no network I/O and resolves nothing: running it with the network unavailable
 * produces identical output.
 *
 * ## The four classes
 *
 * This class is the facade, and its public methods are the ones callers use. The work is done by
 * three classes it builds fresh for every walk (UAMS-Web/uams-statamic#2376):
 *
 * - `LinkSourceWalker` chooses the entries, global-set localizations and terms to read.
 * - `FieldTreeWalker` descends each item's field tree by fieldtype and records the path.
 * - `LinkValueCollector` classifies each value and keeps the occurrences.
 *
 * ## Mutation cost
 *
 * Each mutant runs the covering tests on a Stache-isolated test case, 15.5 s to 26.2 s a mutant.
 * As one class, its roughly 270 mutants needed a mutation phase of 3,264 s to about 7,100 s
 * (118 minutes) in a single job (UAMS-Web/uams-statamic#2269), which is why `ci.yml` sets a
 * 180-minute `mutate-timeout-minutes`. The mutation workflow runs one job per changed file, so
 * the split spreads those mutants over four jobs; the figures for each are recorded on #2376.
 *
 * ## Surviving mutants, and why three classes of them cannot be killed
 *
 * Under the "no unexplained survivors" criterion (UAMS-Web/uams-statamic-archive#2265) every survivor is killed, deleted, or
 * annotated with a reason. The `@pest-mutate-ignore` comments in this file and the three it
 * delegates to are per-line and per-mutator, and each cites one of the three classes below rather
 * than re-arguing it (UAMS-Web/uams-statamic-archive#2274).
 *
 * TYPE-NARROWING GUARDS THE ANALYSER REQUIRES. `Entry::all()`, `GlobalSet::all()` and the term
 * query are typed loosely enough that larastan cannot resolve the methods called on their members
 * at level 10, so each loop opens with an `instanceof` guard. No fixture reaches the false branch,
 * because the facade cannot hand back the wrong type — the guard exists to satisfy the analyser.
 * `InstanceOfToTrue` therefore survives at every such site, and so does `ContinueToBreak` on the
 * `continue` the guard never reaches; the same holds for an `is_string()` or `is_iterable()` guard on
 * an id, a handle or a localization list the facade always returns. Deleting the guard would red one gate
 * to green another, so this is a tension between two gates rather than a coverage gap.
 *
 * FALLBACKS FOR STATES THE CONTRACT EXCLUDES. The same narrowing produces `is_string($x) ? $x : ''`
 * and `$path[0] ?? ''`. The fallback arm is unreachable — a collection handle, a locale and a
 * taxonomy handle are always strings, and `record()` is never called with an empty path — so
 * `EmptyStringToNotEmpty` cannot be observed. Where such an arm IS reached, its result is dropped
 * downstream: `LinkClassifier::classify()` returns null for every bare word a mutant substitutes,
 * measured for `''`, `'a'`, `'x'` and `'0'`.
 *
 * THE STRICT FLAG ON TWO STRINGS. `in_array($type, self::<TYPES>, true)` compares a string against
 * `list<string>`, so loose and strict comparison agree on every input and `TrueToFalse` is
 * unobservable. Identical to the two sites already annotated in LinkClassifier.
 */
final class LinkExtractor
{
    /** @var int Entries loaded during the current walk, so scoping can be asserted on work. */
    // A property default is not a line coverage reaches, so the plugin never runs its mutants; `extract()` and `extractScoped()` set it on every walk
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    private int $entriesLoaded = 0;

    /**
     * @param  LinkClassifier  $classifier  Assigns a kind to each extracted value.
     */
    public function __construct(private readonly LinkClassifier $classifier) {}

    /**
     * Walk every entry, global-set localization and term, and return every link found.
     *
     * @return list<LinkOccurrence> One record per link occurrence, in traversal order.
     */
    public function extract(): array
    {
        [$sources, $collector] = $this->walkers();

        $this->entriesLoaded = $sources->walkEntries();
        $sources->walkGlobals();
        $sources->walkTerms();

        return $collector->occurrences();
    }

    /**
     * Walk only the entries a scan is scoped to (UAMS-Web/uams-statamic-archive#1766).
     *
     * Scoping happens in the QUERY, not by walking everything and discarding the rest. With 255
     * sites that difference is the whole cost of a scoped scan: multisite hydration is this
     * repository's dominant boot cost, and a filter applied after loading pays it in full while
     * appearing, from the row count alone, to have narrowed the work.
     *
     * Globals and terms are walked only for an unscoped run, since neither is addressed by a
     * collection and a site-scoped run reads them through the same site anyway.
     *
     * @param  string|null  $site  Site handle to scope to, or null for every site.
     * @param  string|null  $collection  Collection handle to scope to, or null for every one.
     * @return list<LinkOccurrence>
     */
    public function extractScoped(?string $site = null, ?string $collection = null, ?string $entryId = null): array
    {
        if ($site === null && $collection === null && $entryId === null) {
            return $this->extract();
        }

        [$sources, $collector] = $this->walkers();

        $this->entriesLoaded = $sources->walkEntries($site, $collection, $entryId);

        return $collector->occurrences();
    }

    /**
     * How many entries this extractor actually loaded.
     *
     * Exposed so a test can assert that `--site` and `--collection` narrowed the WORK rather than
     * the output. Counting rows reported cannot tell those apart: both produce the same list.
     */
    public function entriesLoaded(): int
    {
        return $this->entriesLoaded;
    }

    /**
     * Build a fresh walk: a collector that starts empty, and the walkers that feed it.
     *
     * @return array{0: LinkSourceWalker, 1: LinkValueCollector}
     */
    private function walkers(): array
    {
        $collector = new LinkValueCollector($this->classifier);

        return [new LinkSourceWalker(new FieldTreeWalker($collector)), $collector];
    }
}
