<?php

declare(strict_types=1);

namespace App\Support\ListingsManagement;

use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\People\EditingScope\EditingScope;
use UAMSWeb\Aether\People\EditingScope\EditingScopeRegistry;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;

/**
 * Limits Google Business Profile reviews and statistics to the organizations of a
 * user's groups (#1936).
 *
 * `aether-listings-management` asks which entries a user may see the listings of;
 * `aether-people`'s {@see EditingScope} decides it, by the same rules that limit which
 * entries the user may edit. A collection counts only once it is registered with the
 * {@see EditingScopeRegistry}. One that is not registered gives a limited user no
 * entries, so a missing registration hides reviews and never shows them:
 * `clinical_locations` is registered by `aether-clinical` (UAMS-Web/aether-clinical#126).
 */
final readonly class OrganizationEntryScope implements EntryScope
{
    /**
     * The collections whose entries a listing belongs to.
     *
     * @var list<string>
     */
    public const array COLLECTIONS = ['people', 'clinical_locations'];

    /**
     * @param  EditingScope  $scope  The organization rules.
     * @param  EditingScopeRegistry  $registry  The collections the rules apply to.
     */
    public function __construct(
        private EditingScope $scope,
        private EditingScopeRegistry $registry,
    ) {}

    /**
     * The ids of the entries whose listings the user may see, or null for every entry.
     *
     * @param  User  $user  Who is asking.
     * @return list<string>|null
     */
    #[\Override]
    public function entryIds(User $user): ?array
    {
        if (! $this->scope->appliesTo($user)) {
            return null;
        }

        $ids = [];

        foreach (self::COLLECTIONS as $collection) {
            // Asking about an unregistered collection throws
            if ($this->registry->has($collection)) {
                $ids = [...$ids, ...$this->scope->linkedEntryIds($user, $collection)];
            }
        }

        return $ids;
    }

    /**
     * Whether the user may see the listings of one entry, agreeing with {@see entryIds()}.
     *
     * @param  User  $user  Who is asking.
     * @param  string  $entryId  The entry.
     */
    #[\Override]
    public function allows(User $user, string $entryId): bool
    {
        if (! $this->scope->appliesTo($user)) {
            return true;
        }

        $entry = EntryFacade::find($entryId);

        // Equivalent: a collection handle is text or null, and no listed collection is empty
        // or a number, so a loose in_array() matches as the strict one does.
        // owner: @joshdaugherty, review: 2027-01-29
        // @pest-mutate-ignore: TrueToFalse
        return $entry instanceof Entry
            && \in_array($entry->collectionHandle(), self::COLLECTIONS, true)
            && $this->scope->governs($entry)
            && $this->scope->allows($user, $entry);
    }
}
