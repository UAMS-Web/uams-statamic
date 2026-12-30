<?php

declare(strict_types=1);

namespace App\Search;

/**
 * A reader's search phrase, ready to look up (#414). {@see SearchVocabulary::prepare()} makes it.
 */
final readonly class PreparedQuery
{
    /**
     * @param  string  $query  The phrase without its stop words.
     * @param  list<string>  $synonyms  The phrases that name the matched synonym groups by their other terms, each to be looked up on its own. Empty when no group matched.
     */
    public function __construct(
        public string $query,
        public array $synonyms = [],
    ) {}
}
