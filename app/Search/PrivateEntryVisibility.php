<?php

declare(strict_types=1);

namespace App\Search;

use App\Scopes\HidePrivateSearchResults;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Publishing\Support\Entries\PrivateEntryAccess;
use UAMSWeb\Aether\Search\Contracts\EntryVisibility;

/**
 * The private-entry rule for the type-ahead suggestions.
 *
 * Applies the rule {@see ProtectEntry} applies to an entry's URL: a `private` entry
 * shows only to a reader who can view it. The `/search` page applies the same rule
 * through {@see HidePrivateSearchResults}, so the two surfaces cannot disagree.
 */
final class PrivateEntryVisibility implements EntryVisibility
{
    /**
     * @param  PrivateEntryAccess  $privateEntryAccess  Decides whether this reader may see a `private` entry
     */
    public function __construct(private readonly PrivateEntryAccess $privateEntryAccess) {}

    /**
     * {@inheritDoc}
     *
     * Asks the middleware's own rule whether the entry is "Editors Only", so the two read
     * the switch the same way.
     */
    public function canView(Entry $entry): bool
    {
        if (! $this->privateEntryAccess->isPrivate($entry)) {
            return true;
        }

        return $this->privateEntryAccess->canView($entry);
    }
}
