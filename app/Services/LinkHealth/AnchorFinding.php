<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

/**
 * What looking for a link's `#fragment` added to the link's own result (UAMS-Web/uams-statamic#176).
 */
final readonly class AnchorFinding
{
    /**
     * @param  ProbeOutcome  $outcome  `MissingAnchor`, or `Unverifiable` when the page was not read.
     * @param  string  $reason  The missing fragment, or why the page was not read.
     */
    public function __construct(
        public ProbeOutcome $outcome,
        public string $reason,
    ) {}
}
