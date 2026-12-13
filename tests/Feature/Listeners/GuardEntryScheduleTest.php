<?php

declare(strict_types=1);

use App\Listeners\GuardEntrySchedule;
use Illuminate\Support\Facades\Queue;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Contracts\Auth\User;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\User as UserFacade;
use Tests\Support\StacheIsolatedTestCase;

/**
 * Proves a `publish_at` or `unpublish_at` change by a user who cannot publish the
 * entry's collection is put back on save (UAMS-Web/uams-statamic-archive#2552), and that a publisher's,
 * a super user's and a user-less save keep theirs. The "Published" switch itself is
 * Statamic's, guarded by its own publish permission (#2037).
 *
 * Uses {@see StacheIsolatedTestCase} so real entries persist to a throwaway Stache
 * (never production content), which also gives each save a synced original for the
 * changed-field check the listener relies on.
 *
 * Accepted equivalents, annotated in the listener: the filter and reindex over the
 * schedule fields (an unchanged field put back holds the value it already had).
 *
 * @command  php artisan test --compact tests/Feature/Listeners/GuardEntryScheduleTest.php
 */
uses(StacheIsolatedTestCase::class, MockeryPHPUnitIntegration::class);

covers(GuardEntrySchedule::class);

/**
 * Fake the current CP user for the publish-permission guard.
 *
 * @param  list<string>  $permissions
 */
function guardScheduleActingAs(bool $super, array $permissions = []): void
{
    $user = Mockery::mock(User::class);
    $user->shouldReceive('isSuper')->andReturn($super);
    $user->shouldReceive('hasPermission')->andReturnUsing(fn (string $p): bool => in_array($p, $permissions, true));

    UserFacade::shouldReceive('current')->andReturn($user);
}

/**
 * Persist a `schedule_probe` entry, returning it with its original synced.
 *
 * @param  array<string, mixed>  $data
 */
function guardScheduleSavedEntry(string $slug, array $data = []): Statamic\Entries\Entry
{
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    $entry->collection('schedule_probe');
    $entry->slug($slug);
    $entry->data(array_merge(['title' => 'Probe'], $data));
    $entry->save();

    return $entry;
}

beforeEach(function (): void {
    // Record (don't serialize) queued EntrySaved listeners, so a faked current
    // user stamped as the entry's author never hits `serialize()` on a queued job.
    Queue::fake();
    Collection::make('schedule_probe')->save();
});

it('puts back a publish_at or unpublish_at change made by a user who cannot publish', function (string $field): void {
    // Stored by an authorized prior save (no acting user is treated as CLI/import)
    $entry = guardScheduleSavedEntry('schedule-'.$field, [$field => '2026-07-01 09:00']);

    guardScheduleActingAs(super: false, permissions: ['edit schedule_probe entries']);
    $entry->set($field, '2026-06-01 09:00');
    $entry->save();

    expect($entry->get($field))->toBe('2026-07-01 09:00');
})->with(['publish_at', 'unpublish_at']);

it('removes a schedule a user who cannot publish adds to an unscheduled entry', function (): void {
    $entry = guardScheduleSavedEntry('schedule-new');

    guardScheduleActingAs(super: false, permissions: ['edit schedule_probe entries']);
    $entry->set('publish_at', '2026-06-01 09:00');
    $entry->save();

    expect($entry->has('publish_at'))->toBeFalse();
});

it('keeps a schedule set by a user who can publish', function (): void {
    $entry = guardScheduleSavedEntry('schedule-publisher');

    guardScheduleActingAs(super: false, permissions: ['edit schedule_probe entries', 'publish schedule_probe entries']);
    $entry->set('publish_at', '2026-06-01 09:00');
    $entry->set('unpublish_at', '2026-06-30 09:00');
    $entry->save();

    expect($entry->get('publish_at'))->toBe('2026-06-01 09:00')
        ->and($entry->get('unpublish_at'))->toBe('2026-06-30 09:00');
});

it('keeps a schedule set by a super user', function (): void {
    $entry = guardScheduleSavedEntry('schedule-super');

    guardScheduleActingAs(super: true);
    $entry->set('publish_at', '2026-06-01 09:00');
    $entry->save();

    expect($entry->get('publish_at'))->toBe('2026-06-01 09:00');
});

it('keeps a schedule set with no user, as the importer and the command line save', function (): void {
    $entry = guardScheduleSavedEntry('schedule-cli');

    $entry->set('unpublish_at', '2026-06-30 09:00');
    $entry->save();

    expect($entry->get('unpublish_at'))->toBe('2026-06-30 09:00');
});

it('lets a user who cannot publish withdraw a scheduled publish, but not a scheduled unpublish', function (): void {
    $entry = guardScheduleSavedEntry('schedule-withdraw', [
        'publish_at' => '2026-07-01 09:00',
        'unpublish_at' => '2026-08-01 09:00',
    ]);

    guardScheduleActingAs(super: false, permissions: ['edit schedule_probe entries']);
    $entry->remove('publish_at');
    $entry->remove('unpublish_at');
    $entry->save();

    expect($entry->has('publish_at'))->toBeFalse()
        ->and($entry->get('unpublish_at'))->toBe('2026-08-01 09:00');
});

it('leaves the published switch as the save set it', function (bool $published): void {
    $entry = guardScheduleSavedEntry('switch-'.($published ? 'on' : 'off'));

    guardScheduleActingAs(super: false, permissions: ['edit schedule_probe entries']);
    $entry->published($published);
    $entry->save();

    expect($entry->published())->toBe($published);
})->with([true, false]);

it('lets a user publish an entry that has no collection to withhold permission by', function (): void {
    guardScheduleActingAs(super: false);

    $entry = Mockery::mock(Statamic\Entries\Entry::class);
    $entry->shouldReceive('collection')->andReturn(null);

    $canPublish = new ReflectionMethod(GuardEntrySchedule::class, 'canPublish');

    expect($canPublish->invoke(new GuardEntrySchedule, $entry))->toBeTrue();
});
