<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Dismissals;

use App\Services\LinkHealth\ProbeOutcome;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Statamic\Auth\User;
use UnexpectedValueException;

/**
 * Records who accepted which link-health finding, and says which findings are covered (#173).
 *
 * Each acceptance is its own row, written with a single insert, so two people working at once never
 * overwrite each other. Nothing is deleted: a dismissal that no longer stands keeps its row, with
 * who ended it and when.
 */
final class DismissalStore
{
    /**
     * The Control Panel permission that dismissing and revoking both need.
     */
    public const string PERMISSION = 'dismiss link health findings';

    /**
     * How often a write is tried when the database reports that another one is in its way.
     */
    private const int ATTEMPTS = 5;

    /**
     * Accept a finding in the state it was found.
     *
     * Dismissing what already stands in the same state returns the standing record, so the first
     * person's attribution is kept. A changed state ends that record and starts a new one.
     *
     * @throws AuthorizationException When the user may not dismiss findings.
     */
    public function dismiss(LinkFinding $finding, DismissalScope $scope, User $user, ?string $reason = null): LinkDismissal
    {
        $this->authorize($user);

        try {
            return $this->write($finding, $scope, $user, $reason);
        } catch (UniqueConstraintViolationException) {
            // Someone else dismissed it between the read and the insert, so read their record
            return $this->write($finding, $scope, $user, $reason);
        }
    }

    /**
     * Withdraw a standing dismissal, so its finding is reported again.
     *
     * @return bool False when no dismissal with that id stands.
     *
     * @throws AuthorizationException When the user may not dismiss findings.
     */
    public function revoke(int $id, User $user): bool
    {
        $this->authorize($user);

        return $this->end($id, DismissalEnding::Revoked, $user);
    }

    /**
     * List the recorded dismissals, newest first.
     *
     * @param  bool|null  $standing  True for those that stand, false for those that ended, null for all.
     * @param  DismissalScope|null  $scope  Only those of this scope, or null for both.
     * @return list<LinkDismissal>
     */
    public function list(?bool $standing = null, ?DismissalScope $scope = null): array
    {
        $query = DB::table('link_health_dismissals')
            ->when($standing === true, fn (Builder $query): Builder => $query->whereNotNull('active_key'))
            ->when($standing === false, fn (Builder $query): Builder => $query->whereNull('active_key'))
            ->orderByDesc('id');

        if ($scope instanceof DismissalScope) {
            $query->where('scope', $scope->value);
        }

        $dismissals = [];
        foreach ($query->get() as $row) {
            $dismissals[] = $this->hydrate($row);
        }

        return $dismissals;
    }

    /**
     * Say which findings a standing dismissal covers, and whether each is still in the accepted state.
     *
     * A finding covered both by its occurrence and by its URL is suppressed when either accepts its
     * state. A finding no dismissal covers is absent from the result.
     *
     * @param  iterable<LinkFinding>  $findings
     * @return array<string, FindingDismissal> By occurrence key.
     */
    public function cover(iterable $findings): array
    {
        // Read the standing dismissals once, since a scan holds many thousands of findings
        $standing = [];
        foreach ($this->list(standing: true) as $dismissal) {
            $standing[self::activeKey($dismissal->scope, $dismissal->occurrenceKey, $dismissal->value, $dismissal->outcome)] = $dismissal;
        }

        $covered = [];
        foreach ($findings as $finding) {
            foreach (DismissalScope::cases() as $scope) {
                $dismissal = $standing[self::activeKey($scope, $finding->occurrenceKey, $finding->value, $finding->outcome)] ?? null;
                if ($dismissal === null) {
                    continue;
                }

                // An accepted state settles it; a changed one gives way to the other scope
                $accepted = $dismissal->accepts($finding);
                if ($accepted || ! isset($covered[$finding->occurrenceKey])) {
                    $covered[$finding->occurrenceKey] = new FindingDismissal($dismissal, $accepted);
                }

                if ($accepted) {
                    break;
                }
            }
        }

        return $covered;
    }

    /**
     * Read the standing record for a finding, and insert or replace it as needed.
     *
     * The first statement is a write that changes nothing. SQLite locks its whole file for a write,
     * and refuses at once when a transaction that has already read asks for that lock while another
     * holds it. Asking before reading makes the second of two overlapping writes wait instead.
     */
    private function write(LinkFinding $finding, DismissalScope $scope, User $user, ?string $reason): LinkDismissal
    {
        return DB::transaction(function () use ($finding, $scope, $user, $reason): LinkDismissal {
            $activeKey = self::activeKey($scope, $finding->occurrenceKey, $finding->value, $finding->outcome);

            DB::table('link_health_dismissals')->where('active_key', $activeKey)->update(['active_key' => $activeKey]);

            $row = DB::table('link_health_dismissals')->where('active_key', $activeKey)->first();
            if ($row !== null) {
                $standing = $this->hydrate($row);
                if ($standing->accepts($finding)) {
                    return $standing;
                }

                $this->end($standing->id, DismissalEnding::Replaced, $user);
            }

            $reason = trim((string) $reason);
            DB::table('link_health_dismissals')->insert([
                'scope' => $scope->value,
                'occurrence_key' => $scope === DismissalScope::Occurrence ? $finding->occurrenceKey : null,
                'value' => $finding->value,
                'outcome' => $finding->outcome,
                'status' => $finding->status,
                'final_url' => $finding->finalUrl,
                'dismissed_by' => self::userId($user),
                'dismissed_by_name' => self::userName($user),
                'dismissed_at' => now(),
                'reason' => $reason === '' ? null : $reason,
                'active_key' => $activeKey,
            ]);

            return $this->hydrate(DB::table('link_health_dismissals')->where('active_key', $activeKey)->sole());
        }, self::ATTEMPTS);
    }

    /**
     * End a standing dismissal, keeping its row.
     *
     * @return bool False when it did not stand, so an ended record's attribution is never rewritten.
     */
    private function end(int $id, DismissalEnding $as, User $user): bool
    {
        return DB::table('link_health_dismissals')
            ->where('id', $id)
            ->whereNotNull('active_key')
            ->update([
                'ended_as' => $as->value,
                'ended_by' => self::userId($user),
                'ended_by_name' => self::userName($user),
                'ended_at' => now(),
                'active_key' => null,
            ]) === 1;
    }

    /**
     * @throws AuthorizationException When the user may not dismiss findings.
     */
    private function authorize(User $user): void
    {
        if (! $user->can(self::PERMISSION)) {
            throw new AuthorizationException(__('You may not dismiss link health findings.'));
        }
    }

    /**
     * The identity of what a dismissal covers: the occurrence and its target, or the target alone.
     *
     * The target is part of an occurrence's identity, so a link edited to point elsewhere is not
     * covered by the acceptance of the old one. Only a dismissal of the target alone has no
     * occurrence, so the two scopes never share a key.
     *
     * A missing section is found by a scan of its own (#176), which can report the same link that the
     * nightly scan reports as redirected. It has a key of its own, so accepting one of the two
     * findings does not replace the acceptance of the other.
     */
    private static function activeKey(DismissalScope $scope, ?string $occurrenceKey, string $value, string $outcome): string
    {
        $covered = [$scope === DismissalScope::Occurrence ? $occurrenceKey : null, $value];

        if ($outcome === ProbeOutcome::MissingAnchor->value) {
            $covered[] = $outcome;
        }

        return hash('sha256', serialize($covered));
    }

    /**
     * The user's id as a string.
     */
    private static function userId(User $user): string
    {
        $id = $user->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : throw new UnexpectedValueException('A dismissal needs a user with an id.');
    }

    /**
     * The user's name, or their id where they have none. Statamic gives null for an empty name.
     */
    private static function userName(User $user): string
    {
        $name = $user->name();

        return is_string($name) ? $name : self::userId($user);
    }

    /**
     * Turn a stored row into a record.
     */
    private function hydrate(object $row): LinkDismissal
    {
        $data = (array) $row;
        $text = static function (string $column) use ($data): string {
            $value = $data[$column];

            return is_scalar($value) ? (string) $value : throw new UnexpectedValueException("A dismissal has no {$column}.");
        };
        $orNull = static fn (string $column): ?string => isset($data[$column]) ? $text($column) : null;
        $status = $orNull('status');
        $endedAt = $orNull('ended_at');

        return new LinkDismissal(
            (int) $text('id'),
            DismissalScope::from($text('scope')),
            $orNull('occurrence_key'),
            $text('value'),
            $text('outcome'),
            $status === null ? null : (int) $status,
            $orNull('final_url'),
            $text('dismissed_by'),
            $text('dismissed_by_name'),
            Carbon::parse($text('dismissed_at')),
            $orNull('reason'),
            DismissalEnding::tryFrom((string) $orNull('ended_as')),
            $orNull('ended_by'),
            $orNull('ended_by_name'),
            $endedAt === null ? null : Carbon::parse($endedAt),
        );
    }
}
