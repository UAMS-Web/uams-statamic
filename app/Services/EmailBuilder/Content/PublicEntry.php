<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Content;

use App\Services\OrphanedAncestors\OrphanedAncestorResolver;
use App\Services\OrphanedAncestors\OrphanedAncestorResult;
use App\Services\PublishDependencies\PublishDependencyResolver;
use App\Services\PublishDependencies\PublishDependencyResult;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\Publishing\Support\Entries\EntryAccess;

/**
 * Whether every visitor may open an entry's page, so a campaign may list it (#2429).
 *
 * A campaign goes to anyone on its list and stays on a public archive page, so the answer
 * never depends on who is signed in: an editor who may open an Editors Only entry still
 * cannot send it.
 */
final readonly class PublicEntry
{
    /**
     * Hold the site's own access and suppression rules.
     *
     * @param  EntryAccess  $access  The Editors Only switch and the restrictions add-ons supply.
     * @param  PublishDependencyResolver  $dependencies  Entries redirected while what they depend on is down.
     * @param  OrphanedAncestorResolver  $ancestors  Entries redirected while a parent page is unpublished.
     */
    public function __construct(
        private EntryAccess $access,
        private PublishDependencyResolver $dependencies,
        private OrphanedAncestorResolver $ancestors,
    ) {}

    /**
     * Whether an entry is published and nothing keeps a visitor from its page.
     *
     * @param  Entry  $entry  The entry, whose switches a localization reads from its origin.
     */
    public function allows(Entry $entry): bool
    {
        return $entry->status() === 'published'
            && ! $this->access->isRestricted($entry)
            && ! $entry->value('password_protected')
            && ! $entry->getProtectionScheme()
            // Statamic answers an entry whose redirect is 404 with an error page
            && $entry->redirectUrl() !== 404
            && ! $this->dependencies->resolve($entry) instanceof PublishDependencyResult
            && ! $this->ancestors->resolve($entry) instanceof OrphanedAncestorResult;
    }
}
