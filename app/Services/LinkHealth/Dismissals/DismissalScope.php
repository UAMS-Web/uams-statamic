<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Dismissals;

/**
 * How much one dismissal covers (#173).
 */
enum DismissalScope: string
{
    /** One link at one place in one item: the same URL elsewhere is still reported. */
    case Occurrence = 'occurrence';

    /** The same stored target everywhere it appears, on every site. A separate, deliberate choice. */
    case Url = 'url';
}
