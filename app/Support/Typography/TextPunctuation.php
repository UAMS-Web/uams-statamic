<?php

declare(strict_types=1);

namespace App\Support\Typography;

/**
 * Sets the punctuation of one run of text, with no tags in it, as WordPress prints it.
 *
 * It decides as WordPress's `wptexturize()` does for a run between two tags, so an
 * imported page prints the same characters on both sites (#2859): curled quotes and
 * apostrophes, feet and inches, dashes, the ellipsis, and the times and trademark signs.
 */
class TextPunctuation
{
    /**
     * A space as WordPress counts one, for a lookbehind or a lookahead.
     */
    private const string SPACE = '[\r\n\t \x{A0}]|&nbsp;';

    /**
     * Stands for an apostrophe until the closing quotes, the same character, are known.
     */
    private const string APOSTROPHE = "\u{E000}";

    /**
     * The words that start with an apostrophe and not with an opening quote.
     */
    private const string ELIDED = "tain't|twere|twas|tis|twill|til|bout|nuff|round|cause|em";

    /**
     * Set the punctuation of a run of HTML text.
     *
     * @param  string  $text  HTML text with no tags; its quotes may be entities
     * @return string The text as WordPress prints it, or as given when nothing in it changes
     */
    public static function set(string $text): string
    {
        // Read a quote that the template escaped as the quote itself
        $plain = str_replace(['&#039;', '&#39;', '&apos;', '&quot;', '&#034;', '&#34;'], ["'", "'", "'", '"', '"', '"'], $text);

        if (preg_match('/[\'"\-`]|\.{3}|\(tm\)|\dx\d/', $plain) !== 1) {
            // Saves the work only: no step below changes a text that holds none of these
            // owner: @joshdaugherty, review: 2027-01-30
            // @pest-mutate-ignore: RemoveEarlyReturn
            return $text;
        }

        // A step that cannot read the text, because it is not valid UTF-8, ends the chain
        $set = str_replace(['...', '``', "''", ' (tm)'], ['…', '“', '”', ' ™'], $plain);
        $set = self::curlSingle($set);
        $set = $set === null ? null : self::curlDouble($set);

        return ($set === null ? null : self::setDashes($set)) ?? $text;
    }

    /**
     * Curl single quotes and apostrophes, and set feet and minutes as primes.
     *
     * @param  string  $text  The text, with plain quotes
     * @return string|null The text, or null when it cannot be read
     */
    private static function curlSingle(string $text): ?string
    {
        $space = self::SPACE;

        $text = preg_replace([
            // The words that are written with a leading apostrophe
            "/'(?=(?:".self::ELIDED.'))/u',
            // A two-digit year that ends a quotation, then any two-digit year
            "/'(\\d\\d)'(?=\\z|[.,:;!?)}\\-\\]]|&gt;|{$space})/u",
            "/'(\\d\\d)\"(?=\\z|[.,:;!?)}\\-\\]]|&gt;|{$space})/u",
            "/'(?=\\d\\d(?:\\z|(?![%\\d]|[.,]\\d)))/u",
            // A quoted number, then an opening quote
            "/(?<=\\A|{$space})'(\\d[.,\\d]*)'/u",
            "/(?<=\\A|[(\\[{\"\\-]|&lt;|{$space})'/u",
            // An apostrophe inside a word
            "/(?<!{$space})'(?!\\z|[.,:;!?\"'(){}\\[\\]\\-]|&[lg]t;|{$space})/u",
        ], [
            self::APOSTROPHE,
            self::APOSTROPHE.'$1’',
            self::APOSTROPHE.'$1”',
            self::APOSTROPHE,
            '‘$1’',
            '‘',
            self::APOSTROPHE,
        ], $text);

        $text = $text === null ? null : self::close($text, "'", '‘', '’', '′');

        return $text === null ? null : str_replace(self::APOSTROPHE, '’', $text);
    }

    /**
     * Curl double quotes, and set inches and seconds as double primes.
     *
     * @param  string  $text  The text, with plain double quotes
     * @return string|null The text, or null when it cannot be read
     */
    private static function curlDouble(string $text): ?string
    {
        $space = self::SPACE;

        $text = preg_replace([
            "/(?<=\\A|{$space})\"(\\d[.,\\d]*)\"/u",
            "/(?<=\\A|[(\\[{\\-]|&lt;|{$space})\"(?!{$space})/u",
        ], ['“$1”', '“'], $text);

        return $text === null ? null : self::close($text, '"', '“', '”', '″');
    }

    /**
     * Set the dashes, and the times sign between two numbers.
     *
     * @param  string  $text  The text, with its quotes curled
     * @return string|null The text, or null when it cannot be read
     */
    private static function setDashes(string $text): ?string
    {
        $space = self::SPACE;

        return preg_replace([
            '/---/u',
            "/(?<=^|{$space})--(?=$|{$space})/u",
            // Two hyphens, but not those of an encoded domain name
            '/(?<!xn)--/u',
            "/(?<=^|{$space})-(?=$|{$space})/u",
            // A size such as 9x9, but never a hexadecimal number
            '/\b(\d(?(?<=0)[\d.,]+|[\d.,]*))x(\d[\d.,]*)\b/',
        ], ['—', '—', '–', '–', '$1×$2'], $text);
    }

    /**
     * Turn the quotes that are left into closing quotes, or into primes after a digit.
     *
     * A single quote that ends nothing stays straight, as WordPress leaves it.
     *
     * @param  string  $text  The text, with its opening quotes curled
     * @param  string  $quote  The plain quote
     * @param  non-empty-string  $opening  The opening quote
     * @param  string  $closing  The closing quote
     * @param  string  $prime  The sign for feet or inches
     * @return string The text, with a part that cannot be read left as it is
     */
    private static function close(
        string $text,
        string $quote,
        string $opening,
        string $closing,
        string $prime
    ): string {
        $ending = "/{$quote}(?=\\z|[.,:;!?)}\\-\\]]|&gt;|".self::SPACE.')/u';
        $parts = explode($opening, $text);

        foreach ($parts as $index => $part) {
            // Close the quotation this part opened, before a digit can claim its quote
            if ($index > 0 && ! str_contains($part, $closing)) {
                $part = self::closeQuotation($part, $ending, $closing);
            }

            $part = preg_replace(["/(?<=\\d){$quote}/u", $ending], [$prime, $closing], $part) ?? $part;
            $parts[$index] = $quote === '"' ? str_replace('"', $closing, $part) : $part;
        }

        return implode($opening, $parts);
    }

    /**
     * Curl the quote that closes a quotation, where a digit before it leaves it in doubt.
     *
     * @param  string  $part  The text after an opening quote
     * @param  string  $ending  The pattern of a quote that can end a quotation
     * @param  string  $closing  The closing quote
     * @return string The text, with that quote curled
     */
    private static function closeQuotation(string $part, string $ending, string $closing): string
    {
        preg_match_all($ending, $part, $matches, PREG_OFFSET_CAPTURE);
        $offsets = array_column($matches[0], 1);

        // One that follows no digit closes it, and the digits keep their primes
        $afterDigit = array_filter($offsets, fn (int $offset): bool => $offset > 0 && ctype_digit($part[$offset - 1]));
        if ($offsets === [] || count($afterDigit) < count($offsets)) {
            return $part;
        }

        // Otherwise the last one before a period does, or else the last one
        $beforePeriod = array_filter($offsets, fn (int $offset): bool => str_starts_with(substr($part, $offset + 1), '.'));

        return substr_replace($part, $closing, max($beforePeriod ?: $offsets), 1);
    }
}
