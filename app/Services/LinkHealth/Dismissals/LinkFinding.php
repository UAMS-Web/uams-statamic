<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Dismissals;

/**
 * One reported link in the state a scan found it, which is what a dismissal accepts (#173).
 */
final readonly class LinkFinding
{
    /**
     * @param  string  $occurrenceKey  The occurrence's identity as the scan records it: its item, site and field path.
     * @param  string  $value  The stored link target.
     * @param  string  $outcome  The recorded outcome.
     * @param  int|null  $status  The HTTP status the target answered with, or null where none was recorded.
     * @param  string|null  $finalUrl  Where a redirect ended, or null where none was recorded.
     */
    public function __construct(
        public string $occurrenceKey,
        public string $value,
        public string $outcome,
        public ?int $status = null,
        public ?string $finalUrl = null,
    ) {}
}
