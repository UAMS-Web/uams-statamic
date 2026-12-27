<?php

declare(strict_types=1);

use App\Services\LinkHealth\Dismissals\DismissalEnding;
use App\Services\LinkHealth\Dismissals\DismissalScope;
use App\Services\LinkHealth\Dismissals\DismissalStore;
use App\Services\LinkHealth\Dismissals\LinkDismissal;
use App\Services\LinkHealth\Dismissals\LinkFinding;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Contracts\Auth\RoleRepository;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Tests\TestCase;

/**
 * Coverage for {@see DismissalStore}: accepting a link-health finding, and withdrawing that (#173).
 *
 * @command  php artisan test --compact tests/Feature/Services/LinkHealth/Dismissals/DismissalStoreTest.php
 */
uses(TestCase::class, RefreshDatabase::class);

covers(DismissalStore::class, LinkDismissal::class);

/**
 * A user who may do anything. Never saved, so no account file is written.
 */
function dismissalSuperUser(int|string $id, ?string $name): FileUser
{
    $user = mustBe(FileUser::class, User::make(), 'a user');
    $user->id($id);
    $user->email($id.'@example.test');
    $user->set('name', $name);
    $user->makeSuper();

    return $user;
}

/**
 * A user holding one role with the given permissions.
 *
 * @param  list<string>  $permissions
 */
function dismissalRoleUser(string $handle, array $permissions): FileUser
{
    $role = mustBe(FileRole::class, Role::make($handle), 'a role');
    $role->title($handle);
    $role->permissions($permissions);
    $role->save();

    $user = mustBe(FileUser::class, User::make(), 'a user');
    $user->id($handle.'-user');
    $user->email($handle.'@example.test');
    $user->assignRole($handle);

    return $user;
}

/**
 * A link answering 403 at one place in one entry, unless told otherwise.
 */
function dismissalFinding(
    string $key = 'entry:pages:a:default:body.0',
    string $value = 'https://example.org/a',
    string $outcome = 'broken',
    ?int $status = 403,
    ?string $finalUrl = null,
): LinkFinding {
    return new LinkFinding($key, $value, $outcome, $status, $finalUrl);
}

/**
 * Give two people a connection each to one database file, as two web requests have.
 *
 * The `:memory:` database the suite uses belongs to a single connection, so it can show neither a
 * lock nor a wait. A blocked statement fails at once here, where a site would wait for its turn.
 *
 * @param  Closure(Closure(string, Closure(): mixed): mixed): void  $test  Given a function that runs its
 *                                                                         callback on the connection named.
 */
function withTwoDismissalConnections(Closure $test): void
{
    $file = sys_get_temp_dir().'/dismissals-'.bin2hex(random_bytes(8)).'.sqlite';
    touch($file);

    $default = DB::getDefaultConnection();
    $names = ['dismissals_uhura', 'dismissals_scott'];
    $on = static function (string $name, Closure $callback): mixed {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($name);

        try {
            return $callback();
        } finally {
            DB::setDefaultConnection($previous);
        }
    };

    try {
        foreach ($names as $name) {
            config()->set('database.connections.'.$name, [
                'driver' => 'sqlite',
                'database' => $file,
                'prefix' => '',
                'busy_timeout' => 0,
                'journal_mode' => 'wal',
            ]);
        }

        Artisan::call('migrate', [
            '--database' => 'dismissals_uhura',
            '--path' => 'database/migrations/2026_12_27_000000_create_link_health_dismissals_table.php',
            '--force' => true,
        ]);

        $test($on);
    } finally {
        DB::setDefaultConnection($default);
        foreach ($names as $name) {
            DB::purge($name);
        }

        array_map(unlink(...), array_filter([$file, $file.'-wal', $file.'-shm'], is_file(...)));
    }
}

beforeEach(function (): void {
    // Roles are one file, so they are written to a file of this test's own
    $this->rolesFile = sys_get_temp_dir().'/dismissal-roles-'.bin2hex(random_bytes(8)).'.yaml';
    app(RoleRepository::class)->path($this->rolesFile);

    $this->store = new DismissalStore;
    $this->uhura = dismissalSuperUser('uhura', 'Nyota Uhura');
    $this->scott = dismissalSuperUser('scott', 'Montgomery Scott');
});

afterEach(function (): void {
    if (is_file($this->rolesFile)) {
        unlink($this->rolesFile);
    }
});

it('records who accepted a finding, when, why and in what state', function (): void {
    Carbon::setTestNow('2026-12-27 09:30:00');

    $dismissal = $this->store->dismiss(
        dismissalFinding(finalUrl: 'https://example.org/login'),
        DismissalScope::Occurrence,
        $this->uhura,
        '  Behind a sign-in  ',
    );

    expect($dismissal->scope)->toBe(DismissalScope::Occurrence)
        ->and($dismissal->occurrenceKey)->toBe('entry:pages:a:default:body.0')
        ->and($dismissal->value)->toBe('https://example.org/a')
        ->and($dismissal->outcome)->toBe('broken')
        ->and($dismissal->status)->toBe(403)
        ->and($dismissal->finalUrl)->toBe('https://example.org/login')
        ->and($dismissal->dismissedBy)->toBe('uhura')
        ->and($dismissal->dismissedByName)->toBe('Nyota Uhura')
        ->and($dismissal->dismissedAt->toDateTimeString())->toBe('2026-12-27 09:30:00')
        ->and($dismissal->reason)->toBe('Behind a sign-in')
        ->and($dismissal->endedAs)->toBeNull()
        ->and($dismissal->endedBy)->toBeNull()
        ->and($dismissal->endedByName)->toBeNull()
        ->and($dismissal->endedAt)->toBeNull();
});

it('keeps no reason when none was given', function (?string $reason): void {
    expect($this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura, $reason)->reason)->toBeNull();
})->with(['none' => [null], 'blank' => ['   ']]);

it('names a user by id when they have no name', function (?string $name): void {
    $dismissal = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, dismissalSuperUser('chekov', $name));

    expect($dismissal->dismissedByName)->toBe('chekov')
        ->and($dismissal->dismissedBy)->toBe('chekov');
})->with(['none' => [null], 'empty' => ['']]);

it('records a numeric user id as text', function (): void {
    $dismissal = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, dismissalSuperUser(1701, null));

    expect($dismissal->dismissedBy)->toBe('1701')
        ->and($dismissal->dismissedByName)->toBe('1701');
});

it('suppresses only the dismissed occurrence of a URL', function (): void {
    $dismissed = dismissalFinding();
    $elsewhere = dismissalFinding('entry:pages:b:default:body.0');
    $this->store->dismiss($dismissed, DismissalScope::Occurrence, $this->uhura);

    $covered = $this->store->cover([$dismissed, $elsewhere]);

    expect(array_keys($covered))->toBe([$dismissed->occurrenceKey])
        ->and($covered[$dismissed->occurrenceKey]->suppressed)->toBeTrue();
});

it('suppresses a URL everywhere when it is dismissed as a URL', function (): void {
    $first = dismissalFinding();
    $elsewhere = dismissalFinding('entry:pages:b:health:body.0');
    $other = dismissalFinding('entry:pages:c:default:body.0', 'https://example.org/other');

    $dismissal = $this->store->dismiss($first, DismissalScope::Url, $this->uhura);
    $covered = $this->store->cover([$first, $elsewhere, $other]);

    expect($dismissal->occurrenceKey)->toBeNull()
        ->and(array_keys($covered))->toBe([$first->occurrenceKey, $elsewhere->occurrenceKey])
        ->and($covered[$elsewhere->occurrenceKey]->suppressed)->toBeTrue();
});

it('reports a finding again, as previously dismissed, once its state changes', function (LinkFinding $accepted, LinkFinding $now): void {
    $this->store->dismiss($accepted, DismissalScope::Occurrence, $this->uhura, 'Expected');

    $covered = $this->store->cover([$now]);

    expect($covered[$now->occurrenceKey]->suppressed)->toBeFalse()
        ->and($covered[$now->occurrenceKey]->dismissal->reason)->toBe('Expected');
})->with([
    'a 403 becomes a 404' => fn (): array => [dismissalFinding(), dismissalFinding(status: 404)],
    'a redirect ends elsewhere' => fn (): array => [
        dismissalFinding(outcome: 'redirected', status: 200, finalUrl: 'https://example.org/one'),
        dismissalFinding(outcome: 'redirected', status: 200, finalUrl: 'https://example.org/two'),
    ],
    'the outcome changes' => fn (): array => [dismissalFinding(status: null), dismissalFinding(outcome: 'unreachable', status: null)],
]);

it('keeps a finding suppressed when only a detail that is not its state differs', function (LinkFinding $accepted, LinkFinding $now): void {
    $this->store->dismiss($accepted, DismissalScope::Occurrence, $this->uhura);

    expect($this->store->cover([$now])[$now->occurrenceKey]->suppressed)->toBeTrue();
})->with([
    'a redirect to sign in carries a new token' => fn (): array => [
        dismissalFinding(outcome: 'redirected', status: 200, finalUrl: 'https://example.org/login?state=one#top'),
        dismissalFinding(outcome: 'redirected', status: 200, finalUrl: 'https://example.org/login#form?state=two'),
    ],
    'a redirect recorded without a destination' => fn (): array => [
        dismissalFinding(outcome: 'redirected', status: 200),
        dismissalFinding(outcome: 'redirected', status: 200),
    ],
    'a refused link was sent somewhere else on the way' => fn (): array => [
        dismissalFinding(finalUrl: 'https://example.org/login'),
        dismissalFinding(finalUrl: 'https://example.org/denied'),
    ],
]);

it('does not cover a link edited to point somewhere else', function (): void {
    $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura);

    expect($this->store->cover([dismissalFinding(value: 'https://example.org/new')]))->toBe([]);
});

it('suppresses a finding when either of its two dismissals accepts its state', function (int $occurrenceStatus, int $urlStatus, bool $suppressed, DismissalScope $by): void {
    $this->store->dismiss(dismissalFinding(status: $occurrenceStatus), DismissalScope::Occurrence, $this->uhura);
    $this->store->dismiss(dismissalFinding(status: $urlStatus), DismissalScope::Url, $this->uhura);

    $finding = dismissalFinding(status: 404);
    $covered = $this->store->cover([$finding])[$finding->occurrenceKey];

    expect($covered->suppressed)->toBe($suppressed)
        ->and($covered->dismissal->scope)->toBe($by);
})->with([
    'both accept' => [404, 404, true, DismissalScope::Occurrence],
    'only the occurrence accepts' => [404, 403, true, DismissalScope::Occurrence],
    'only the URL accepts' => [403, 404, true, DismissalScope::Url],
    'neither accepts' => [403, 410, false, DismissalScope::Occurrence],
]);

it('keeps the first attribution when the same state is dismissed twice', function (): void {
    $first = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura, 'First');
    $second = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->scott, 'Second');

    expect($second->id)->toBe($first->id)
        ->and($second->dismissedBy)->toBe('uhura')
        ->and($second->reason)->toBe('First')
        ->and($this->store->list())->toHaveCount(1);
});

it('keeps the acceptance of a redirect and of a missing section of the same link apart', function (DismissalScope $scope): void {
    $redirect = dismissalFinding(value: 'https://example.org/a#hours', outcome: 'redirected', status: 200, finalUrl: 'https://example.org/b#hours');
    $section = dismissalFinding(value: 'https://example.org/a#hours', outcome: 'missing_anchor', status: 200, finalUrl: 'https://example.org/b#hours');

    $first = $this->store->dismiss($redirect, $scope, $this->uhura);

    // Accepting the redirect says nothing about the section, so its finding is not a changed one
    expect($this->store->cover([$section]))->toBe([]);

    $this->store->dismiss($section, $scope, $this->uhura);

    expect($this->store->list(standing: true))->toHaveCount(2)
        ->and($this->store->cover([$redirect])[$redirect->occurrenceKey]->suppressed)->toBeTrue()
        ->and($this->store->cover([$section])[$section->occurrenceKey]->suppressed)->toBeTrue();

    $this->store->revoke($first->id, $this->uhura);

    expect($this->store->cover([$redirect]))->toBe([])
        ->and($this->store->cover([$section])[$section->occurrenceKey]->suppressed)->toBeTrue();
})->with([
    'one occurrence' => [DismissalScope::Occurrence],
    'the URL everywhere' => [DismissalScope::Url],
]);

it('replaces a dismissal when a changed state is accepted, and keeps the old record', function (): void {
    $old = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura);
    $new = $this->store->dismiss(dismissalFinding(status: 404), DismissalScope::Occurrence, $this->scott);

    $ended = $this->store->list(standing: false);

    expect($this->store->list(standing: true))->toEqual([$new])
        ->and($new->status)->toBe(404)
        ->and($new->dismissedBy)->toBe('scott')
        ->and($ended)->toHaveCount(1)
        ->and($ended[0]->id)->toBe($old->id)
        ->and($ended[0]->endedAs)->toBe(DismissalEnding::Replaced)
        ->and($ended[0]->endedBy)->toBe('scott');
});

it('keeps both when two people dismiss different findings', function (): void {
    $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura);
    $this->store->dismiss(dismissalFinding('entry:pages:b:default:body.0'), DismissalScope::Occurrence, $this->scott);

    expect(array_column($this->store->list(standing: true), 'dismissedBy'))->toBe(['scott', 'uhura']);
});

it('returns the other record when someone dismisses the same finding first', function (): void {
    // Take the row another user's dismissal writes, then put it back between the read and the insert
    $theirs = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->scott);
    $row = (array) DB::table('link_health_dismissals')->sole();
    DB::table('link_health_dismissals')->delete();

    $raced = false;
    DB::listen(function (QueryExecuted $query) use (&$raced, $row): void {
        if (! $raced && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'link_health_dismissals')) {
            $raced = true;
            DB::table('link_health_dismissals')->insert($row);
        }
    });

    // Theirs is committed elsewhere, so it outlives this user's rolled-back attempt
    $rolledBack = 0;
    Event::listen(function (TransactionRolledBack $event) use (&$rolledBack, $row): void {
        $rolledBack++;
        DB::table('link_health_dismissals')->insert($row);
    });

    $mine = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura);

    expect($rolledBack)->toBe(1)
        ->and($mine)->toEqual($theirs)
        ->and($this->store->list())->toHaveCount(1);
});

it('makes a second dismissal wait for one that is under way, and saves both', function (string $theirKey, int $records, string $keptBy): void {
    withTwoDismissalConnections(function (Closure $on) use ($theirKey, $records, $keptBy): void {
        $theirs = fn (): mixed => $on('dismissals_scott', fn (): LinkDismissal => $this->store->dismiss(
            dismissalFinding($theirKey),
            DismissalScope::Occurrence,
            $this->scott,
        ));

        // Scott dismisses after Uhura's transaction has read, and before it inserts
        $refusal = null;
        DB::listen(function (QueryExecuted $query) use (&$refusal, $theirs): void {
            if ($refusal === null && $query->connectionName === 'dismissals_uhura' && str_starts_with($query->sql, 'select')) {
                $refusal = '';

                try {
                    $theirs();
                } catch (QueryException $e) {
                    $refusal = $e->getMessage();
                }
            }
        });

        $on('dismissals_uhura', fn (): LinkDismissal => $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura));

        expect($refusal)->toContain('database is locked');

        // Uhura's is saved, so Scott's turn has come
        $dismissal = mustBe(LinkDismissal::class, $theirs(), 'a dismissal');

        expect($dismissal->dismissedBy)->toBe($keptBy)
            ->and($on('dismissals_uhura', fn (): array => $this->store->list()))->toHaveCount($records);
    });
})->with([
    'different findings' => ['entry:pages:b:default:body.0', 2, 'scott'],
    'the same finding' => ['entry:pages:a:default:body.0', 1, 'uhura'],
]);

it('tries again when the database refuses a dismissal because another write is under way', function (): void {
    withTwoDismissalConnections(function (Closure $on): void {
        $other = DB::connection('dismissals_scott');
        $other->beginTransaction();
        $other->table('link_health_dismissals')->update(['reason' => null]);

        // The other write ends once this one has been refused
        $refused = 0;
        Event::listen(function (TransactionRolledBack $event) use (&$refused, $other): void {
            if ($event->connectionName === 'dismissals_uhura' && ++$refused === 1) {
                $other->commit();
            }
        });

        $on('dismissals_uhura', fn (): LinkDismissal => $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura));

        expect($refused)->toBe(1)
            ->and($on('dismissals_uhura', fn (): array => $this->store->list()))->toHaveCount(1);
    });
});

it('gives up after five tries while another write stays under way', function (): void {
    withTwoDismissalConnections(function (Closure $on): void {
        $other = DB::connection('dismissals_scott');
        $other->beginTransaction();
        $other->table('link_health_dismissals')->update(['reason' => null]);

        $refused = 0;
        Event::listen(function (TransactionRolledBack $event) use (&$refused): void {
            $refused += $event->connectionName === 'dismissals_uhura' ? 1 : 0;
        });

        expect(fn (): mixed => $on('dismissals_uhura', fn (): LinkDismissal => $this->store->dismiss(
            dismissalFinding(),
            DismissalScope::Occurrence,
            $this->uhura,
        )))->toThrow(QueryException::class, 'database is locked')
            ->and($refused)->toBe(5);

        $other->rollBack();
    });
});

it('reports a finding again once its dismissal is revoked, and keeps who revoked it', function (): void {
    $dismissal = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura);
    Carbon::setTestNow('2026-12-28 10:00:00');

    expect($this->store->revoke($dismissal->id, $this->scott))->toBeTrue()
        ->and($this->store->cover([dismissalFinding()]))->toBe([]);

    $ended = $this->store->list()[0];

    expect($ended->endedAs)->toBe(DismissalEnding::Revoked)
        ->and($ended->endedBy)->toBe('scott')
        ->and($ended->endedByName)->toBe('Montgomery Scott')
        ->and($ended->endedAt?->toDateTimeString())->toBe('2026-12-28 10:00:00')
        ->and($ended->dismissedBy)->toBe('uhura');
});

it('does not revoke twice, or revoke what does not exist', function (): void {
    $dismissal = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura);
    $this->store->revoke($dismissal->id, $this->scott);

    expect($this->store->revoke($dismissal->id, $this->uhura))->toBeFalse()
        ->and($this->store->revoke($dismissal->id + 1, $this->uhura))->toBeFalse()
        ->and($this->store->list()[0]->endedBy)->toBe('scott');
});

it('can dismiss a finding again after it was revoked', function (): void {
    $first = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura);
    $this->store->revoke($first->id, $this->uhura);
    $second = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->scott);

    expect($second->id)->not->toBe($first->id)
        ->and($this->store->list())->toHaveCount(2)
        ->and($this->store->list(standing: true))->toEqual([$second]);
});

it('lists the dismissals of one scope, newest first', function (): void {
    $this->store->dismiss(dismissalFinding(), DismissalScope::Url, $this->uhura);
    $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura);

    expect(array_column($this->store->list(), 'scope'))->toBe([DismissalScope::Occurrence, DismissalScope::Url])
        ->and(array_column($this->store->list(scope: DismissalScope::Url), 'scope'))->toBe([DismissalScope::Url]);
});

it('refuses a user without the permission, and changes nothing', function (): void {
    $editor = dismissalRoleUser('dismissal_editor', ['access cp']);
    $standing = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $this->uhura);

    expect(fn () => $this->store->dismiss(dismissalFinding('entry:pages:b:default:body.0'), DismissalScope::Occurrence, $editor))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $this->store->revoke($standing->id, $editor))->toThrow(AuthorizationException::class)
        ->and($this->store->list())->toEqual([$standing]);
});

it('allows a user whose role holds the permission', function (): void {
    $user = dismissalRoleUser('dismissal_steward', ['access cp', DismissalStore::PERMISSION]);

    // The role went to this test's own file, not to the site's
    expect($this->rolesFile)->toBeFile();

    $dismissal = $this->store->dismiss(dismissalFinding(), DismissalScope::Occurrence, $user);

    expect($dismissal->dismissedBy)->toBe('dismissal_steward-user')
        ->and($this->store->revoke($dismissal->id, $user))->toBeTrue();
});
