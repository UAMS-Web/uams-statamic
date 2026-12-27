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
     * @param  string|null  $synonyms  A second phrase that names the matched synonym groups by their other terms, or null when no group matched.
     * @param  bool  $isOneTerm  Whether the whole phrase is one term of a synonym group, so any other term of the group answers all of it.
     */
    public function __construct(
        public string $query,
        public ?string $synonyms = null,
        public bool $isOneTerm = false,
    ) {}
}
