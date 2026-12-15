<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\User as UserFacade;
use Statamic\Fields\Blueprint as BlueprintModel;
use Statamic\Statamic;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Publishing\Http\Middleware\MarkProtectedEntryUncacheable;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing;

/**
 * The site takes its access gate (#2056) and its publishing workflow (#2003) from
 * `uams-web/aether-publishing`, each registered once.
 *
 * The add-on's own suite covers what the classes do. These show what only the site can: that
 * its group, its schedule and its save each carry one copy, that its two collections take
 * part, and that the add-on reads the `editors_only` field the site stores.
 *
 * @command  php artisan test --compact tests/Feature/Publishing/PublishingAddonWiringTest.php
 */
uses(StacheIsolatedTestCase::class);

beforeEach(function (): void {
    // Record (don't serialize) queued EntrySaved listeners.
    Queue::fake();

    Collection::make('people')->save();

    /** @var BlueprintModel $blueprint */
    $blueprint = Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        'editors_only' => ['type' => 'toggle', 'localizable' => false],
        'publish_at' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false],
        'unpublish_at' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false],
    ]);
    $blueprint->setHandle('person');
    $blueprint->setNamespace('collections.people');
    $blueprint->save();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Build a person with the given switch and stored values, unsaved.
 *
 * @param  array<string, mixed>  $data
 */
function publishingAddonPerson(string $slug, bool $published, array $data): Entry
{
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection('people');
    $entry->blueprint('person');
    $entry->slug($slug);
    $entry->published($published);
    $entry->data(['title' => 'Person '.$slug] + $data);

    return $entry;
}

it('runs one access gate and one uncacheable marker on a frontend route', function (): void {
    $route = app('router')->getRoutes()->match(Request::create('/publishing-addon-probe'));

    // Matched on the class name alone, so a second copy from any namespace is counted
    $names = array_map(
        class_basename(...),
        array_filter(app('router')->gatherRouteMiddleware($route), is_string(...)),
    );

    expect(array_count_values($names))->toMatchArray([
        class_basename(ProtectEntry::class) => 1,
        class_basename(MarkProtectedEntryUncacheable::class) => 1,
    ]);
})->coversNothing();

it('schedules the job once, at the configured cadence, in the display timezone', function (): void {
    $jobs = array_values(array_filter(
        app(Schedule::class)->events(),
        fn (ScheduledEvent $event): bool => str_contains($event->getSummaryForDisplay(), class_basename(ApplyScheduledPublishing::class)),
    ));

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->getSummaryForDisplay())->toBe(ApplyScheduledPublishing::class)
        ->and($jobs[0]->expression)->toBe(config('scheduled_publishing.schedule.cron'))
        ->and($jobs[0]->timezone)->toBe(Statamic::displayTimezone());
})->coversNothing();

it('applies a due schedule to an Editors Only person and keeps it to editors only', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-15 17:00:00', 'UTC'));

    $person = publishingAddonPerson('editors-only', false, [
        'publish_at' => '2026-06-15 16:59',
        'editors_only' => true,
    ]);
    $person->save();

    (new ApplyScheduledPublishing)->handle();

    $found = mustBe(Entry::class, EntryFacade::find($person->id()), 'the scheduled person');

    expect($found->published())->toBeTrue()
        ->and($found->get('publish_at'))->toBeNull()
        ->and($found->get('editors_only'))->toBeTrue();
})->coversNothing();

it('puts back a schedule, and Editors Only turned off, by a user who cannot publish', function (): void {
    $person = publishingAddonPerson('guarded', true, ['editors_only' => true]);
    $person->save();

    $user = Mockery::mock(User::class);
    $user->shouldReceive('isSuper')->andReturn(false);
    $user->shouldReceive('hasPermission')->andReturn(false);
    $user->shouldReceive('id')->andReturn('non-publisher');
    UserFacade::shouldReceive('current')->andReturn($user);

    $stored = mustBe(Entry::class, EntryFacade::find($person->id()), 'the stored person');
    $stored->set('publish_at', '2030-01-01 09:00');
    $stored->set('editors_only', false);
    $stored->save();

    expect($stored->get('publish_at'))->toBeNull()
        ->and($stored->get('editors_only'))->toBeTrue();
})->coversNothing();

it('keeps the tag usable in content an editor enters', function (): void {
    $person = publishingAddonPerson('content-tag', true, ['editors_only' => true]);
    $person->save();

    $user = Mockery::mock(User::class);
    $user->shouldReceive('isSuper')->andReturn(true);
    $user->shouldReceive('id')->andReturn('super');
    UserFacade::shouldReceive('current')->andReturn($user);

    // Untrusted, as a field with Antlers enabled is parsed; `@default` covers only tags under `App\`
    $out = (string) Antlers::parse(
        '{{ if {can_view_private_entry :id="person_id"} }}yes{{ else }}no{{ /if }}',
        ['person_id' => $person->id()],
    );

    expect($out)->toBe('yes');
})->coversNothing();
