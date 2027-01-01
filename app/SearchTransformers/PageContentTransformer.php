<?php

declare(strict_types=1);

namespace App\SearchTransformers;

use Statamic\Contracts\Search\Searchable;
use Statamic\Entries\Entry;

/**
 * Adds the `content` field of a page to the site search (#2884).
 *
 * Only the collections whose `content` is the text of a page take part. An entry of
 * any other collection is found by its title, as before.
 */
final class PageContentTransformer
{
    /**
     * The collections whose `content` the site search reads.
     *
     * @var list<string>
     */
    public const array COLLECTIONS = ['clinical_expertise', 'pages'];

    /**
     * The stored `content` of a page, or null for anything else.
     *
     * The value is returned under its field handle because Statamic reads a returned
     * array as a list of fields.
     *
     * @param  mixed  $value  Stored rich text
     * @param  string  $field  Field handle
     * @param  Searchable  $searchable  Item being indexed
     * @return array<string, mixed>
     */
    public function handle(
        mixed $value,
        string $field,
        Searchable $searchable
    ): array {
        $isPage = $searchable instanceof Entry
            && \in_array($searchable->collectionHandle(), self::COLLECTIONS, true);

        return [$field => $isPage ? $value : null];
    }
}
