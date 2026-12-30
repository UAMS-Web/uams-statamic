<?php

declare(strict_types=1);

namespace App\Search;

use Statamic\Facades\GlobalSet;
use Statamic\Globals\Variables;

/**
 * The synonym groups and stop words of the site search (#414).
 *
 * Both lists are kept in the `search_vocabulary` global set, so an editor changes them in the
 * Control Panel. They are applied to what the reader types and never to what is indexed, so a
 * change to them needs no reindex. Loupe has a stop-word setting of its own, which is not used
 * here because it is part of the index: changing it means building the index again.
 *
 * Words are compared without regard to case, apostrophes, or punctuation around a word. The terms
 * of a synonym group are also compared without a final "s", so "Kidneys" is the same word as
 * "kidney". Stop words are not, so "does" as a stop word leaves the surname "Doe" in a search.
 */
final class SearchVocabulary
{
    /**
     * The global set that holds both lists.
     */
    public const string GLOBAL_HANDLE = 'search_vocabulary';

    /**
     * Prepare what a reader typed: drop its stop words, and name the synonyms of its terms.
     *
     * A quoted phrase and a word excluded with a leading `-` are Loupe's search syntax. Both are
     * kept as typed, and neither is matched against the lists. When nothing but stop words was
     * typed, they are all kept, so the search still has something to look for.
     *
     * @param  string  $query  What the reader typed.
     * @param  int  $maxWords  The most words the search engine reads from one phrase. A synonym that would pass it is left out.
     */
    public function prepare(string $query, int $maxWords): PreparedQuery
    {
        $stopWords = array_flip(array_map(self::fold(...), $this->stopWords()));

        [$words, $syntax] = self::split($query);

        $kept = array_values(array_filter($words, fn (string $word): bool => ! isset($stopWords[self::fold($word)])));

        // Keep the stop words when they are all there is to look for
        if ($kept === [] && array_filter($syntax, fn (string $part): bool => ! str_starts_with($part, '-')) === []) {
            return new PreparedQuery($query);
        }

        $prepared = $kept === $words ? $query : implode(' ', [...$kept, ...$syntax]);

        // The engine reads no further than this, so a very long phrase costs no more to match
        $read = \array_slice($kept, 0, $maxWords);

        [$rest, $synonyms, $matches] = $this->matchGroups($read, $stopWords);

        // The reader's own words come first, so a long list of synonyms never pushes one of them out
        $parts = [...$rest, ...$syntax];
        $room = $maxWords - self::countWords(implode(' ', $parts));
        $quoted = [];

        foreach ($synonyms as $synonym) {
            $size = self::countWords($synonym);

            if ($size > $room) {
                continue;
            }

            // Quoted, so the engine finds the term itself and not each of its words, nor a near spelling
            $quoted[] = '"'.$synonym.'"';
            $room -= $size;
        }

        // When the reader typed one term and nothing else, each synonym answers the whole search. The
        // engine scores a hit by the share of the phrase it holds, so each is a phrase of its own.
        if ($quoted === [] || ($matches === 1 && $parts === [] && $read === $kept)) {
            return new PreparedQuery($prepared, $quoted);
        }

        return new PreparedQuery($prepared, [implode(' ', [...$parts, ...$quoted])]);
    }

    /**
     * Take the terms of synonym groups out of a list of words, the longest term first.
     *
     * @param  list<string>  $words  The words, in the order typed.
     * @param  array<string, int>  $stopWords  The folded stop words, as keys.
     * @return array{list<string>, array<string>, int} The words no group holds, the other terms of the groups that matched, and how many terms were taken out.
     */
    private function matchGroups(array $words, array $stopWords): array
    {
        // Index each group by the words of each of its terms
        $groups = $this->synonymGroups();
        $byTerm = [];

        foreach ($groups as $number => $terms) {
            foreach ($terms as $term) {
                $byTerm[self::termKey($term, $stopWords)][] = $number;
            }
        }

        $rest = [];
        $synonyms = [];
        $typed = [];
        $taken = [];
        $matches = 0;

        foreach ($words as $position => $word) {
            // Pass over the words of a term already taken out
            if (isset($taken[$position])) {
                continue;
            }

            // Read on from this word, and keep the longest term that starts with it
            $run = [];
            $found = null;

            foreach (\array_slice($words, $position) as $next) {
                $run[] = self::normalize($next);
                $key = implode(' ', $run);

                if (isset($byTerm[$key])) {
                    $found = $key;
                    $taken = \array_slice($words, $position, \count($run), true);
                }
            }

            if ($found === null) {
                $rest[] = $word;

                continue;
            }

            foreach ($byTerm[$found] as $number) {
                // Keep both of two forms such as "pediatric" and "pediatrics": a quoted term finds only itself
                foreach ($groups[$number] as $term) {
                    $synonyms[mb_strtolower($term)] ??= $term;
                }
            }

            $typed[$found] = $found;
            $matches++;
        }

        // The first lookup already searches for the terms typed, and a term with an empty key names no words
        $others = array_filter($synonyms, function (string $term) use ($typed, $stopWords): bool {
            $key = self::termKey($term, $stopWords);

            return $key !== '' && ! isset($typed[$key]);
        });

        return [$rest, $others, $matches];
    }

    /**
     * Split what was typed into its plain words and the parts that use the engine's search syntax.
     *
     * @param  string  $query  What the reader typed.
     * @return array{list<string>, list<string>} The plain words, then the quoted phrases and excluded words.
     */
    private static function split(string $query): array
    {
        preg_match_all('/-?"[^"]*"?|[^\s"]+/u', $query, $found);

        $words = [];
        $syntax = [];

        // Text that is not valid UTF-8 has no parts, so it is searched for as typed
        foreach ($found[0] as $part) {
            // Skip a part with no letter or digit in it, such as a dash between two words
            if (self::fold($part) === '') {
                continue;
            }

            if (str_starts_with($part, '-') || str_starts_with($part, '"')) {
                $syntax[] = $part;
            } else {
                $words[] = $part;
            }
        }

        return [$words, $syntax];
    }

    /**
     * A term as its normalized words joined by spaces, without stop words, as a typed phrase is compared.
     *
     * @param  array<string, int>  $stopWords  The folded stop words, as keys.
     */
    private static function termKey(string $term, array $stopWords): string
    {
        $words = array_map(self::fold(...), preg_split('/\s+/u', $term) ?: []);
        $kept = array_filter($words, fn (string $word): bool => $word !== '' && ! isset($stopWords[$word]));

        return implode(' ', array_map(self::normalize(...), $kept));
    }

    /**
     * A word in lowercase, without apostrophes or the punctuation around it.
     */
    private static function fold(string $word): string
    {
        $word = str_replace(["'", "\u{2019}"], '', mb_strtolower($word));

        return preg_match('/[\p{L}\p{N}](?:.*[\p{L}\p{N}])?/us', $word, $found) === 1 ? $found[0] : '';
    }

    /**
     * A word of a synonym term in the form terms are compared in, without a final "s".
     */
    private static function normalize(string $word): string
    {
        $word = self::fold($word);

        // A short word keeps its "s": "gas", "ivs"
        return mb_strlen($word) > 3 && str_ends_with($word, 's') ? mb_substr($word, 0, -1) : $word;
    }

    /**
     * How many words the search engine reads in a phrase.
     */
    private static function countWords(string $phrase): int
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $phrase, $found);

        return \count($found[0]);
    }

    /**
     * The words to leave out of a search.
     *
     * @return list<string>
     */
    private function stopWords(): array
    {
        return self::strings($this->value('stop_words'));
    }

    /**
     * The groups of terms that mean the same, each with at least two terms.
     *
     * @return list<list<string>>
     */
    private function synonymGroups(): array
    {
        $rows = $this->value('synonyms');
        $groups = [];

        foreach (\is_array($rows) ? $rows : [] as $row) {
            $terms = self::strings(\is_array($row) ? ($row['terms'] ?? null) : null);

            if (\count($terms) > 1) {
                $groups[] = $terms;
            }
        }

        return $groups;
    }

    /**
     * One field of the global set, or null when the set or the field is absent.
     */
    private function value(string $field): mixed
    {
        $variables = GlobalSet::findByHandle(self::GLOBAL_HANDLE)?->inDefaultSite();

        return $variables instanceof Variables ? $variables->get($field) : null;
    }

    /**
     * The usable strings of a stored list: trimmed, without quotation marks, none empty.
     *
     * The list field stores a number typed in it as a number, so those are read back as text.
     *
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        $strings = [];

        foreach (\is_array($value) ? $value : [] as $item) {
            $text = \is_scalar($item) ? trim(str_replace('"', '', (string) $item)) : '';

            if ($text !== '') {
                $strings[] = $text;
            }
        }

        return $strings;
    }
}
