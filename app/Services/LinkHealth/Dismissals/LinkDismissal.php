<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Dismissals;

use App\Services\LinkHealth\ResolutionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One recorded acceptance of a link-health finding, standing or ended (#173).
 */
final readonly class LinkDismissal
{
    /**
     * @param  int  $id  The record's id.
     * @param  DismissalScope  $scope  Whether it covers one occurrence or the target everywhere.
     * @param  string|null  $occurrenceKey  The occurrence, or null for a URL-level dismissal.
     * @param  string  $value  The stored link target.
     * @param  string  $outcome  The accepted outcome.
     * @param  int|null  $status  The accepted HTTP status.
     * @param  string|null  $finalUrl  The accepted redirect destination.
     * @param  string  $dismissedBy  The accepting user's id.
     * @param  string  $dismissedByName  The accepting user's name at the time.
     * @param  Carbon  $dismissedAt  When it was accepted.
     * @param  string|null  $reason  Why, where the user said.
     * @param  DismissalEnding|null  $endedAs  How it ended, or null while it stands.
     * @param  string|null  $endedBy  The id of the user who ended it.
     * @param  string|null  $endedByName  That user's name at the time.
     * @param  Carbon|null  $endedAt  When it ended.
     */
    public function __construct(
        public int $id,
        public DismissalScope $scope,
        public ?string $occurrenceKey,
        public string $value,
        public string $outcome,
        public ?int $status,
        public ?string $finalUrl,
        public string $dismissedBy,
        public string $dismissedByName,
        public Carbon $dismissedAt,
        public ?string $reason,
        public ?DismissalEnding $endedAs,
        public ?string $endedBy,
        public ?string $endedByName,
        public ?Carbon $endedAt,
    ) {}

    /**
     * Whether a finding is still in the state this dismissal accepted.
     *
     * A `403` that became a `404`, or a redirect that now ends elsewhere, is a different state.
     * Where a link that is not reported as a redirect was sent on the way is not part of its state.
     */
    public function accepts(LinkFinding $finding): bool
    {
        if ($this->outcome !== $finding->outcome || $this->status !== $finding->status) {
            return false;
        }

        return $this->outcome !== ResolutionState::Redirected->value
            || self::destination($this->finalUrl) === self::destination($finding->finalUrl);
    }

    /**
     * A redirect's destination without its query or fragment.
     *
     * A sign-in page is often reached with a new token in the query each time, which would
     * otherwise bring the finding back on every scan.
     */
    private static function destination(?string $url): string
    {
        return Str::before(Str::before((string) $url, '#'), '?');
    }
}
