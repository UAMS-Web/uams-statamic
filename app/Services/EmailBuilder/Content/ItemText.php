<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Content;

use Illuminate\Support\Str;

/**
 * Reads the text and addresses a campaign's content item is made of.
 */
final class ItemText
{
    /**
     * The most items one content set lists, as the add-on's own `limit` field allows.
     */
    public const int MAX_ITEMS = 10;

    /**
     * How long a summary may be before it is cut, as in the add-on's own source.
     */
    private const int SUMMARY_LENGTH = 200;

    /**
     * A value as one line of plain text: tags removed and entities read. A `<` that opens no
     * tag, as in "below <140", is text and stays.
     *
     * @param  mixed  $value  The saved text or HTML; anything but a string is empty.
     */
    public static function plain(mixed $value): string
    {
        if (! \is_string($value)) {
            return '';
        }

        // Keep the words of neighboring blocks apart, then drop the tags
        $text = Str::of($value)
            ->replaceMatches('#</(?:p|div|li|td|h[1-6])>|<br\s*/?>#i', ' ')
            ->replaceMatches('#<!--.*?-->|</?[a-z][^<>]*>#is', '')
            ->toString();

        return Str::squish(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * A value as a plain-text summary, cut to length.
     *
     * @param  mixed  $value  The saved text or HTML.
     */
    public static function summary(mixed $value): string
    {
        return Str::limit(self::plain($value), self::SUMMARY_LENGTH);
    }

    /**
     * An address an email can link to, or null for anything but an absolute web address.
     *
     * @param  mixed  $value  The address.
     */
    public static function webAddress(mixed $value): ?string
    {
        return \is_string($value) && preg_match('#\Ahttps?://#i', $value) === 1 ? $value : null;
    }

    /**
     * The strings a set's field holds, one or many.
     *
     * @param  mixed  $value  The saved value.
     * @return list<string>
     */
    public static function strings(mixed $value): array
    {
        return array_values(array_filter(
            \is_array($value) ? $value : [$value],
            fn (mixed $item): bool => \is_string($item) && $item !== '',
        ));
    }

    /**
     * How many items a set asks for, between 1 and {@see self::MAX_ITEMS}.
     *
     * @param  mixed  $value  The set's saved `limit`; 3 when it holds no number.
     */
    public static function limit(mixed $value): int
    {
        return is_numeric($value) ? max(1, min(self::MAX_ITEMS, (int) $value)) : 3;
    }
}
