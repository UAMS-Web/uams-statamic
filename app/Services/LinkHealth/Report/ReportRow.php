<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Report;

use App\Services\LinkHealth\Dismissals\LinkFinding;

/**
 * One reported link, as the last full scan stored it (#174).
 */
final readonly class ReportRow
{
    /**
     * @param  int  $id  The stored row's id.
     * @param  LinkFinding  $finding  The link and the state it was found in.
     * @param  string  $itemType  `entry`, `global` or `term`.
     * @param  string  $container  The collection, global set or taxonomy handle.
     * @param  string  $itemId  The id of the item the link is in.
     * @param  string  $site  The site whose content holds the link.
     * @param  string  $location  The field and the position within it, such as `page_builder.2.cta.url`.
     * @param  string  $kind  The stored classification.
     * @param  string|null  $reason  Why the address was not reached.
     * @param  bool  $newlyBroken  True when it broke since the scan before.
     * @param  bool  $previouslyDismissed  True when it was dismissed in a state it is no longer in.
     */
    public function __construct(
        public int $id,
        public LinkFinding $finding,
        public string $itemType,
        public string $container,
        public string $itemId,
        public string $site,
        public string $location,
        public string $kind,
        public ?string $reason,
        public bool $newlyBroken,
        public bool $previouslyDismissed,
    ) {}
}
