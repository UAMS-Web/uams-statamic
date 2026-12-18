<?php

declare(strict_types=1);

namespace App\Stache;

use Statamic\Stache\Stores\EntriesStore as BaseStore;

/**
 * Stache entries store override that wires the child store to the app's
 * CollectionEntriesStore.
 *
 * It holds no code a mutator changes (one property default), so a mutation shard of it
 * creates no mutants. The shared chain fails a zero-mutant shard unless the file carries
 * the `@pest-mutate-ignore` text, and this mention is that explanation
 * (UAMS-Web/uams-statamic#2161).
 */
class EntriesStore extends BaseStore
{
    /** @var class-string<CollectionEntriesStore> */
    protected $childStore = CollectionEntriesStore::class;
}
