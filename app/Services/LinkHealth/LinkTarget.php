<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

/**
 * Where checking one link ended: the final answer's status, and any redirects on the way
 * (UAMS-Web/uams-statamic#172).
 *
 * Recorded beside the outcome rather than folded into it, because a link that redirects and then
 * fails is broken and still has a final address worth showing.
 */
final readonly class LinkTarget
{
    /**
     * @param  int|null  $status  The final answer's HTTP status, or null when there was none: an
     *                            internal target is looked up rather than requested.
     * @param  string|null  $finalUrl  Where the redirects ended, or null when nothing redirected.
     * @param  int|null  $hops  How many redirects were followed, or null when nothing redirected.
     * @param  RedirectChange|null  $change  What the redirects changed, or null when nothing
     *                                       redirected.
     */
    public function __construct(
        public ?int $status = null,
        public ?string $finalUrl = null,
        public ?int $hops = null,
        public ?RedirectChange $change = null,
    ) {}

    /**
     * The target reached after following redirects from one address to another.
     *
     * @param  string  $original  The address requested first.
     * @param  string  $final  The address the last answer came from.
     * @param  int  $hops  How many redirects were followed.
     * @param  int|null  $status  The final answer's HTTP status, or null when there was none.
     * @return self The target, carrying no redirect when the address did not change.
     */
    public static function reached(string $original, string $final, int $hops, ?int $status = null): self
    {
        $change = RedirectChange::between($original, $final);

        return $change instanceof RedirectChange
            ? new self($status, $final, $hops, $change)
            : new self($status);
    }

    /**
     * Whether an editor is told about this target's redirects.
     *
     * @param  bool  $reportCosmetic  Whether a cosmetic redirect is reported.
     * @return bool True for a substantive redirect, and for a cosmetic one when those are reported.
     */
    public function isReportedRedirect(bool $reportCosmetic): bool
    {
        return $this->change === RedirectChange::Substantive
            || ($this->change === RedirectChange::Cosmetic && $reportCosmetic);
    }
}
