<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Report;

use App\Services\LinkHealth\ProbeOutcome;
use App\Services\LinkHealth\ResolutionState;

/**
 * What an editor can narrow the Link Health report to (#174).
 *
 * Coarser than the stored outcomes: a missing page, an unpublished one and a failing address are
 * all broken links to the person reading the report, and each row still says which it is.
 */
enum ReportOutcome: string
{
    /** The link does not lead anywhere. */
    case Broken = 'broken';

    /** The link works, and only through a redirect. */
    case Redirected = 'redirected';

    /** The link could not be checked from where the scan ran. */
    case Unverifiable = 'unverifiable';

    /** The link checker may not request the address. */
    case Refused = 'refused';

    /** Someone accepted the link as it is. */
    case Dismissed = 'dismissed';

    /**
     * The stored outcomes this covers.
     *
     * @return list<string> Every reported outcome for a dismissed link, which can have any of them.
     */
    public function stored(): array
    {
        return match ($this) {
            self::Broken => self::broken(),
            self::Redirected => [ProbeOutcome::Redirected->value],
            self::Unverifiable => [ProbeOutcome::Unverifiable->value],
            self::Refused => [ProbeOutcome::Refused->value],
            self::Dismissed => self::reported(),
        };
    }

    /**
     * Every stored outcome the report shows: all but those of links that work or were not checked.
     *
     * @return list<string>
     */
    public static function reported(): array
    {
        return [
            ...self::broken(),
            ProbeOutcome::Redirected->value,
            ProbeOutcome::Unverifiable->value,
            ProbeOutcome::Refused->value,
        ];
    }

    /**
     * @return list<string>
     */
    private static function broken(): array
    {
        $broken = [];

        foreach ([...ProbeOutcome::cases(), ...ResolutionState::cases()] as $outcome) {
            if ($outcome->isBroken()) {
                $broken[] = $outcome->value;
            }
        }

        return $broken;
    }
}
