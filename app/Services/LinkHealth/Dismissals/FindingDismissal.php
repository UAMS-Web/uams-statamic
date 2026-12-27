<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Dismissals;

/**
 * What a standing dismissal means for one finding (#173).
 */
final readonly class FindingDismissal
{
    /**
     * @param  LinkDismissal  $dismissal  The dismissal that covers the finding.
     * @param  bool  $suppressed  True when the finding is still in the accepted state and is not
     *                            reported. False when its state has changed, so it is reported again
     *                            as previously dismissed.
     */
    public function __construct(
        public LinkDismissal $dismissal,
        public bool $suppressed,
    ) {}
}
