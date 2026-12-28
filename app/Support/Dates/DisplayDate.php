<?php

declare(strict_types=1);

namespace App\Support\Dates;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Statamic\Entries\Entry;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Value;
use Statamic\Fieldtypes\Date;
use Statamic\Statamic;

/**
 * The calendar day a stored date is shown as (#2508).
 *
 * Dates are stored in UTC and read in Central time, so the day of a stored time is the day in
 * `statamic.system.display_timezone`: a post published at 7 p.m. is stored on the next day.
 *
 * A date saved without a time is stored as midnight and names that day in every time zone.
 * Converting it would move it to the day before. A stored time can be midnight UTC too, at 6 p.m.
 * Central in winter and 7 p.m. in summer. Only the entry can tell the two apart: its `date` always
 * has a time when the blueprint's field has the time turned on, as in `Entry::hasTime()`.
 */
final class DisplayDate
{
    /**
     * The date in the display time zone, or as it is stored when it has no time.
     *
     * @param  DateTimeInterface  $date  The stored date.
     * @param  mixed  $entryDate  The `date` of the page or list item being printed, as Antlers holds it.
     */
    public static function from(DateTimeInterface $date, mixed $entryDate = null): CarbonImmutable
    {
        $stored = CarbonImmutable::instance($date);

        return $stored->isStartOfDay() && ! self::isEntryTime($stored, $entryDate)
            ? $stored
            : $stored->setTimezone(Statamic::displayTimezone());
    }

    /**
     * Whether the date is the publish date of an entry that always stores a time with it.
     */
    private static function isEntryTime(CarbonImmutable $stored, mixed $entryDate): bool
    {
        $entry = $entryDate instanceof Value ? $entryDate->augmentable() : null;

        if (! $entry instanceof Entry) {
            return false;
        }

        $published = $entry->date();

        // Another date field of the same entry says nothing about its own time
        if (
            ! $published instanceof DateTimeInterface
            || $published->getTimestamp() !== $stored->getTimestamp()
        ) {
            return false;
        }

        $blueprint = $entry->blueprint();
        $field = $blueprint instanceof Blueprint ? $blueprint->field('date') : null;
        $fieldtype = $field instanceof Field ? $field->fieldtype() : null;

        return $fieldtype instanceof Date && $fieldtype->timeEnabled() === true;
    }
}
