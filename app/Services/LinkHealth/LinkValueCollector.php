<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

/**
 * Turn a stored value into link occurrences, and keep them (UAMS-Web/uams-statamic#2376).
 *
 * The third of the three parts `LinkExtractor` was split into: given a value and where it was
 * found, classify each link it holds and record one `LinkOccurrence` for each. The surviving
 * mutants its `@pest-mutate-ignore` comments name are argued in `LinkExtractor`'s docblock.
 */
final class LinkValueCollector
{
    /** @var list<LinkOccurrence> Occurrences collected during the current walk. */
    private array $occurrences = [];

    /**
     * @param  LinkClassifier  $classifier  Assigns a kind to each extracted value.
     */
    public function __construct(private readonly LinkClassifier $classifier) {}

    /**
     * The occurrences recorded so far, in the order they were found.
     *
     * @return list<LinkOccurrence>
     */
    public function occurrences(): array
    {
        return $this->occurrences;
    }

    /**
     * Collect a relation field's stored references, which may be a single value or a list.
     *
     * @param  mixed  $value  The stored value: one reference or a list of them.
     * @param  bool  $bareIdIsRelation  True for `entries`, where a bare id means a relation.
     * @param  bool  $selectsAcrossSites  Whether the field sets `select_across_sites`.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    public function collectRelation(mixed $value, bool $bareIdIsRelation, bool $selectsAcrossSites, OccurrenceContext $context, array $path): void
    {
        foreach ($this->scalars($value) as [$index, $item]) {
            $this->record($item, $context, $index === null ? $path : [...$path, $index], $bareIdIsRelation, $selectsAcrossSites);
        }
    }

    /**
     * Collect a value that is, in whole, a link.
     *
     * @param  mixed  $value  The stored value.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    public function collectValue(mixed $value, OccurrenceContext $context, array $path): void
    {
        foreach ($this->scalars($value) as [$index, $item]) {
            $this->record($item, $context, $index === null ? $path : [...$path, $index], false, false);
        }
    }

    /**
     * Scrape `href` and `src` attributes out of markup.
     *
     * Scoped to fieldtypes that actually render markup — a bare-URL regex over every string is
     * exactly the false-positive source this extractor exists to avoid.
     *
     * @param  mixed  $value  The stored markup.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    public function collectMarkup(mixed $value, OccurrenceContext $context, array $path): void
    {
        // Class 2: this arm is an optimization, not a behavior. An empty string carries no `href`
        // and no markdown target, so skipping the scan and running it produce the same output.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        if (! \is_string($value) || $value === '') {
            return;
        }

        // `preg_match_all()` returns an int for this pattern and can only return false on a malformed
        // one, so neither this test nor the mutant's inverted form can ever be true.
        // @pest-mutate-ignore: FalseToTrue
        if (preg_match_all('/(?:href|src)\s*=\s*"([^"]*)"|(?:href|src)\s*=\s*\'([^\']*)\'/i', $value, $matches, PREG_SET_ORDER) === false) {
            return;
        }

        foreach ($matches as $match) {
            // Group 2 is ABSENT whenever the double-quoted alternative matched, so this default is
            // genuinely reached -- measured: `href="D"` yields `[full, 'D']` and `href=''` yields
            // `[full, '']`, neither carrying an index 2. Group 1 is present in every match either
            // alternative can produce, so it needs no default and having one was dead code.
            // Split onto its own line so the reachable `!== ''` below stays independently killable.
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $singleQuoted = $match[2] ?? '';
            // Class 2 again, and this one was learned the hard way: measurement says group 1 is
            // present in every match either alternative can produce, so the default is dead --
            // but larastan types the set as `array{0: string, 1?: string, 2?: string}` and reds
            // `offsetAccess.notFound` without it. Unreachable at runtime, required by the gate.
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $doubleQuoted = $match[1] ?? '';
            $href = $doubleQuoted !== '' ? $doubleQuoted : $singleQuoted;

            // Class 2: an empty `href` that reaches `record()` is dropped by the classifier, which
            // returns null for the empty string -- measured, along with 'a', 'x' and '0'. This guard
            // saves a call rather than changing the result.
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            if ($href !== '') {
                $this->record($href, $context, $path, false, false);
            }
        }

        // Markdown link and image targets, which carry no href attribute.
        if (
            // `preg_match_all()` returns an int for this pattern and can only return false on a
            // malformed one, so neither this test nor the mutant's inverted form can ever be false.
            // @pest-mutate-ignore: FalseToTrue
            preg_match_all('/!?\[[^\]]*\]\(([^)\s]+)/', $value, $mdMatches) !== false
        ) {
            foreach ($mdMatches[1] as $target) {
                $this->record($target, $context, $path, false, false);
            }
        }
    }

    /**
     * Normalize a stored value to the scalar strings it contains, each with its list index.
     *
     * Returned as a list of pairs rather than index => string, because PHP casts a null array key
     * to the empty string: keying a scalar under null and testing `$index === null` at the call
     * site silently appends an empty path segment to every occurrence.
     *
     * @param  mixed  $value  One string, or a list of them.
     * @return list<array{0: int|null, 1: string}> Index (null when the value was scalar) and string.
     */
    private function scalars(mixed $value): array
    {
        if (\is_string($value)) {
            return [[null, $value]];
        }

        if (! \is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $index => $item) {
            if (\is_string($item) && \is_int($index)) {
                $out[] = [$index, $item];
            }
        }

        return $out;
    }

    /**
     * Classify one value and record it when it is a link.
     *
     * @param  string  $value  The stored value.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  The full path to the value, including its field handle.
     * @param  bool  $fromRelationField  Whether a bare id here means an entry relation.
     * @param  bool  $selectsAcrossSites  Whether the field sets `select_across_sites`.
     */
    private function record(string $value, OccurrenceContext $context, array $path, bool $fromRelationField, bool $selectsAcrossSites): void
    {
        $kind = $this->classifier->classify($value, $fromRelationField);

        if (! $kind instanceof LinkKind) {
            return;
        }

        // Class 2: `record()` is never called with an empty path -- every caller descends through
        // `walkField`, which prepends the field handle -- so the `??` arm is unreachable.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $field = $path[0] ?? '';

        $this->occurrences[] = new LinkOccurrence(
            $context->itemType,
            $context->container,
            $context->id,
            $context->site,
            // Class 2: `$path` is typed `list<string|int>` so larastan requires the cast, but the first
            // segment is always a blueprint field handle, which is a string. The cast converts nothing.
            // @pest-mutate-ignore: RemoveStringCast
            (string) $field,
            \array_slice($path, 1),
            $value,
            $kind,
            $selectsAcrossSites,
        );
    }
}
