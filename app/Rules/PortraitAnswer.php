<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use Statamic\Assets\Asset;
use Statamic\Facades\Asset as AssetFacade;

/**
 * Require an answer to a portrait question, except of a portrait that was imported or was already
 * stored when the exemption was introduced (UAMS-Web/uams-statamic#2745).
 *
 * The answer is required of a new upload, which carries {@see self::NEW_UPLOAD}, of a portrait that
 * already has one, so it cannot be cleared, and wherever the portrait cannot be told.
 */
class PortraitAnswer implements ValidationRule
{
    /**
     * The asset data key that marks a portrait uploaded since the exemption was introduced.
     */
    public const string NEW_UPLOAD = 'portrait_answers_due';

    /**
     * Run the rule on an empty value too.
     */
    // A property's default is not a line that runs, so no test counts as covering it.
    // PortraitAnswerExemptionTest fails when it is false, since the rule then asks nothing.
    // owner: @joshdaugherty, review: 2027-01-28
    // @pest-mutate-ignore: TrueToFalse
    public bool $implicit = true;

    /**
     * The portrait whose stored values are being validated outside its own save request.
     */
    private static ?Asset $validating = null;

    /**
     * Validate a portrait's stored values, naming it, since the values alone do not.
     *
     * @template TResult
     *
     * @param  Asset  $asset  The portrait.
     * @param  Closure(): TResult  $validation  Runs the validator.
     * @return TResult
     */
    public static function validating(Asset $asset, Closure $validation): mixed
    {
        $previous = self::$validating;
        self::$validating = $asset;

        try {
            return $validation();
        } finally {
            self::$validating = $previous;
        }
    }

    /**
     * Fail an empty answer where one is required.
     *
     * @param  string  $attribute  The question's field handle.
     * @param  mixed  $value  The submitted answer. A "no" is an answer; an empty list is not.
     * @param  Closure(string): PotentiallyTranslatedString  $fail  Reports the failure.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (blank($value) && $this->required($attribute)) {
            $fail('validation.required')->translate();
        }
    }

    /**
     * Whether the portrait being validated has to answer the question.
     *
     * @param  string  $handle  The question's field handle.
     */
    private function required(string $handle): bool
    {
        $asset = self::$validating ?? $this->savedAsset();

        if (! $asset instanceof Asset || filled($asset->get($handle))) {
            return true;
        }

        return blank($asset->get('original_wordpress_url')) && filled($asset->get(self::NEW_UPLOAD));
    }

    /**
     * The asset the Control Panel is saving, which its request names and its validator does not.
     */
    private function savedAsset(): ?Asset
    {
        $encoded = request()->route('encoded_asset');

        // Decoded as the Control Panel's own controller decodes it
        /** @var ?Asset $asset */
        $asset = \is_string($encoded) ? AssetFacade::find(base64_decode($encoded)) : null;

        return $asset;
    }
}
