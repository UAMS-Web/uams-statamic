<?php

declare(strict_types=1);

namespace App\Tags;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Tags\Parameters;
use Statamic\Tags\Tags;
use UAMSWeb\Aether\Publishing\Support\Entries\PrivateEntryAccess;

/**
 * The {{ nav_item_excluded }} tag: whether the primary navigation leaves out an item.
 *
 * The flags are read from the item's own entry, never from template scope. A nav item
 * with no value of its own for `hide_from_menu`, `password_protected` or
 * `editors_only` (a typed URL has none) would otherwise take the value of the page
 * being viewed (UAMS-Web/uams-statamic#2849).
 */
class NavItemExcluded extends Tags
{
    /** The one navigation whose items an editor places by hand. */
    private const string HAND_LISTED = 'primary_navigation';

    /**
     * The {{ nav_item_excluded :id="entry_id" :handle="..." }} tag.
     *
     * An item with no entry is a typed URL and is always kept. `hide_from_menu` keeps
     * an entry out of the page-tree navigation only: a hand-listed item prints
     * (UAMS-Web/uams-statamic#2850). Password-protected and editors-only entries are
     * left out of every navigation, except editors-only for a user who may view it.
     */
    public function index(): bool
    {
        /** @var Parameters $params */
        $params = $this->params;
        $id = $params->get('id');

        if (! \is_string($id) && ! \is_int($id)) {
            return false;
        }

        $entry = EntryFacade::find((string) $id);

        if (! $entry instanceof Entry) {
            return false;
        }

        if ($params->get('handle') !== self::HAND_LISTED && (bool) $entry->value('hide_from_menu')) {
            return true;
        }

        if ((bool) $entry->value('password_protected')) {
            return true;
        }

        return (bool) $entry->value('editors_only') && ! app(PrivateEntryAccess::class)->canView($entry);
    }
}
