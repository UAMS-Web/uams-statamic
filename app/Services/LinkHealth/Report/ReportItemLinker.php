<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Report;

use App\Services\LinkHealth\ContentItemType;
use Statamic\Auth\User;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Term;
use Statamic\Globals\GlobalSet as GlobalSetItem;
use Statamic\Globals\Variables;
use Statamic\Taxonomies\LocalizedTerm;

/**
 * Finds the entry, global set or term a stored link is in, as it is now (#174, #175).
 */
final class ReportItemLinker
{
    /**
     * The item's title and edit screen where the user may view it, and its id otherwise.
     *
     * A title may be one of a draft, so it needs the same permission as the item.
     *
     * @param  string  $itemType  `entry`, `global` or `term`.
     * @param  string  $itemId  The stored item id.
     * @param  string  $site  The site whose version of the item holds the link.
     * @return array{title: string, edit_url: string|null}
     */
    public function describe(string $itemType, string $itemId, string $site, User $user): array
    {
        $item = match ($itemType) {
            ContentItemType::Entry->value => $this->entry($itemId, $site),
            ContentItemType::Global->value => $this->global($itemId, $site),
            ContentItemType::Term->value => $this->term($itemId, $site),
            default => null,
        };

        if ($item === null || ! $user->can('view', $item)) {
            return ['title' => $itemId, 'edit_url' => null];
        }

        $title = $item instanceof EntryItem ? $item->value('title') : $item->title();
        $url = $item->editUrl();

        return [
            'title' => is_string($title) && $title !== '' ? $title : $itemId,
            'edit_url' => is_string($url) ? $url : null,
        ];
    }

    private function entry(string $id, string $site): ?EntryItem
    {
        $entry = Entry::find($id);
        $localized = $entry instanceof EntryItem ? $entry->in($site) : null;

        // Equivalent: the value is an entry or null already, and the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        return $localized instanceof EntryItem ? $localized : null;
    }

    private function global(string $handle, string $site): ?Variables
    {
        $set = GlobalSet::findByHandle($handle);
        $localized = $set instanceof GlobalSetItem ? $set->in($site) : null;

        // Equivalent: the value is the set's variables or null already, and the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        return $localized instanceof Variables ? $localized : null;
    }

    private function term(string $id, string $site): ?LocalizedTerm
    {
        $term = Term::find($id);
        $localized = $term instanceof LocalizedTerm ? $term->in($site) : null;

        // Equivalent: the value is a localized term or null already, and the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        return $localized instanceof LocalizedTerm ? $localized : null;
    }
}
