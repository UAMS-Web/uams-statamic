<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use UAMSWeb\Aether\Shared\Rules\BaseValidationRule;

/**
 * Checks a person's name, or one part of it: letters A to Z with or without
 * diacritics (U+00C0 to U+017F), joined by single spaces, hyphens and
 * apostrophes.
 *
 * A period is allowed in two places only, both before a name:
 *   - after each of up to two opening initials (`J. Smith`, `J.R. Smith`,
 *     `J.R.Smith`);
 *   - in `St.` followed by a space (`St. James`).
 *
 * One apostrophe may end the name (`Sana'`).
 *
 * An initial that stands alone or after a name is entered without its period
 * (`L`, `Daniel R`), so `L.`, `J.R.` and `Daniel R.` are refused. So are other
 * abbreviations (`Smith Jr.`), commas, quotation marks, digits and letters of
 * other alphabets.
 */
class Name extends BaseValidationRule
{
    /**
     * Validate that the input value conforms to the allowed name format using a
     * regular expression.
     *
     * @param  string  $attribute  The name of the field being validated
     * @param  string  $value  The prepared string value to validate
     * @param  Closure  $fail  The closure to call if validation fails
     */
    protected function validateValue(
        string $attribute,
        string $value,
        Closure $fail
    ): void {
        // Check if the value matches the allowed name format
        if (
            ! \preg_match(
                '/^(?:(?:[a-zA-Z\x{00C0}-\x{017F}]\.\s?){0,2}|St\.\s)[a-zA-Z\x{00C0}-\x{017F}]+(?:[\s\-\'][a-zA-Z\x{00C0}-\x{017F}]+)*\'?$/uD',
                $value
            )
        ) {
            // If the pattern doesn't match, fail validation with a specific message
            $fail(__('statamic::validation.name'));
        }
    }
}
