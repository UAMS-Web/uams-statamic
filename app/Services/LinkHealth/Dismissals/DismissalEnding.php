<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Dismissals;

/**
 * How a dismissal stopped standing (#173).
 */
enum DismissalEnding: string
{
    /** Someone withdrew it, so the finding is reported again. */
    case Revoked = 'revoked';

    /** The link's state changed and someone accepted the new state, which a new dismissal records. */
    case Replaced = 'replaced';
}
