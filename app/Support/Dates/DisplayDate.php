<?php

declare(strict_types=1);

namespace App\Support\Dates;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Statamic\Statamic;

/**
 * The calendar day a stored date is shown as (#2508).
 *
 * Dates are stored in UTC and read in Central time, so the day of a stored time is the day in
 * `statamic.system.display_timezone`: a post published at 7 p.m. is stored on the next day.
 *
 * A date saved without a time is stored as midnight and names that day in every time zone.
 * Converting it would move it to the day before. Statamic tells the two apart in the same way,
 * in `Entry::hasTime()`.
 */
final class DisplayDate
{
    /**
     * The date in the display time zone, or as it is stored when it has no time.
     *
     * @param  DateTimeInterface  $date  The stored date.
     */
    public static function from(DateTimeInterface $date): CarbonImmutable
    {
        $stored = CarbonImmutable::instance($date);

        return $stored->isStartOfDay()
            ? $stored
            : $stored->setTimezone(Statamic::displayTimezone());
    }
}
