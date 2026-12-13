<?php

declare(strict_types=1);

use App\Entries\EntryRepository;
use App\Listeners\SyncEntryPublishedStatus;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Storage;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Entries\Entry;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\User;
use Tests\Support\StacheIsolatedTestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\withoutMiddleware;

uses(StacheIsolatedTestCase::class);

/**
 * Save & Publish on a published page keeps it published (#2036).
 *
 * Drives the Control Panel the way the edit form does: it reads the form's
 * values from the edit endpoint, changes one word, and sends them back to the
 * update endpoint with the Published switch as the form holds it. The page
 * stores no `status_and_visibility`, like the home page in the content
 * repository, so the form fills that field from its `draft` default.
 *
 * The Control Panel loads the entry with `Entry::find()`, which the site's
 * `EntryRepository` overrides. Before #2036 that copy carried no original state,
 * so every field read as changed and the listener let the filled-in `draft`
 * decide. The last test checks `find()` directly.
 *
 * The acting user is never saved, so nothing is written to the `users` submodule.
 *
 * @command  php artisan test --compact tests/Feature/CP/Collections/SaveAndPublishKeepsPublishedTest.php
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);

    $collection = Collection::make('pages');
    $collection->sites(['default']);
    $collection->save();

    // The page blueprint's asset fields preload their containers when the edit form loads
    Storage::fake('save-publish-probe');

    foreach (['audio', 'captions', 'files', 'images', 'logos', 'portraits', 'portraits_wide'] as $handle) {
        $container = mustBe(Statamic\Assets\AssetContainer::class, AssetContainer::make($handle), 'the probe asset container');
        $container->disk('save-publish-probe');
        $container->save();
    }
});

/**
 * Save a page entry with the given data and published state.
 *
 * @param  array<string, mixed>  $data
 */
function saveAndPublishProbePage(string $slug, array $data, bool $published): Entry
{
    $entry = mustBe(Entry::class, EntryFacade::make(), 'the probe page');
    $entry->collection('pages');
    $entry->locale('default');
    $entry->id('save-publish-'.$slug);
    $entry->slug($slug);
    $entry->blueprint('basic_page');
    $entry->data(array_merge(['title' => 'Kirk', 'excerpt' => 'The bridge of the Enterprise.'], $data));
    $entry->published($published);
    $entry->save();

    return $entry;
}

/**
 * An unsaved super user.
 */
function saveAndPublishProbeUser(): FileStatamicUser
{
    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('save-publish-probe-user');
    $user->email('save-publish-probe@example.test');
    $user->makeSuper();

    return $user;
}

/**
 * Load the edit form's values for a page, apply the changes, and send the update
 * request the form sends, returning the entry as stored afterwards.
 *
 * @param  array<string, mixed>  $changes
 */
function saveAndPublishThroughControlPanel(string $id, array $changes): Entry
{
    actingAs(saveAndPublishProbeUser());

    $edit = getJson(mustBeString(cp_route('collections.entries.edit', ['pages', $id]), 'the edit route'));
    $edit->assertOk();

    $values = mustBeArray($edit->json('values'), 'the edit form values');
    $values = array_merge($values, $changes);

    // The form leaves out a field its conditions hide, as the password is unless the page is protected
    if (($values['password_protected'] ?? null) !== true) {
        unset($values['visibility_password']);
    }

    $update = patchJson(
        mustBeString(cp_route('collections.entries.update', ['pages', $id]), 'the update route'),
        array_merge($values, ['_blueprint' => 'basic_page', '_localized' => []]),
    );
    $update->assertOk();

    return mustBe(Entry::class, EntryFacade::find($id), 'the saved page');
}

it('keeps a published page with no stored status published when only its title changes', function (): void {
    saveAndPublishProbePage('bridge', [], published: true);

    $saved = saveAndPublishThroughControlPanel('save-publish-bridge', ['title' => 'Spock']);

    expect($saved->get('title'))->toBe('Spock')
        ->and($saved->published())->toBeTrue()
        ->and($saved->get('status_and_visibility'))->toBe('published');
})->covers(SyncEntryPublishedStatus::class);

it('keeps a published page whose status is published published when only its title changes', function (): void {
    saveAndPublishProbePage('sickbay', ['status_and_visibility' => 'published'], published: true);

    $saved = saveAndPublishThroughControlPanel('save-publish-sickbay', ['title' => 'McCoy']);

    expect($saved->published())->toBeTrue()
        ->and($saved->get('status_and_visibility'))->toBe('published');
})->covers(SyncEntryPublishedStatus::class);

it('publishes a draft page whose status is draft when the Published switch is turned on', function (): void {
    saveAndPublishProbePage('engineering', ['status_and_visibility' => 'draft'], published: false);

    $saved = saveAndPublishThroughControlPanel('save-publish-engineering', ['published' => true]);

    expect($saved->published())->toBeTrue()
        ->and($saved->get('status_and_visibility'))->toBe('published');
})->covers(SyncEntryPublishedStatus::class);

it('leaves a draft page with no stored status a draft when only its title changes', function (): void {
    saveAndPublishProbePage('galley', [], published: false);

    $saved = saveAndPublishThroughControlPanel('save-publish-galley', ['title' => 'Sulu']);

    expect($saved->published())->toBeFalse()
        ->and($saved->get('status_and_visibility'))->toBe('draft');
})->covers(SyncEntryPublishedStatus::class);

it('finds an entry with its stored state as its original, so nothing reads as changed', function (): void {
    saveAndPublishProbePage('ready-room', [], published: true);

    $found = mustBe(Entry::class, EntryFacade::find('save-publish-ready-room'), 'the found page');

    expect($found->getOriginal('published'))->toBeTrue()
        ->and($found->getOriginal('title'))->toBe('Kirk')
        ->and($found->isDirty())->toBeFalse();
})->covers(EntryRepository::class);

it('keeps an unpublished localization of a published page unpublished when only its title changes', function (): void {
    $collection = mustBe(Statamic\Entries\Collection::class, Collection::find('pages'), 'the pages collection');
    $collection->sites(['default', 'health']);
    $collection->save();

    $origin = saveAndPublishProbePage('observation', ['status_and_visibility' => 'published'], published: true);

    $localization = mustBe(Entry::class, $origin->makeLocalization('health'), 'the localization');
    $localization->id('save-publish-observation-health');
    $localization->published(false);
    $localization->save();

    actingAs(saveAndPublishProbeUser());
    $edit = getJson(mustBeString(cp_route('collections.entries.edit', ['pages', 'save-publish-observation-health']), 'the edit route'));
    $edit->assertOk();
    $values = mustBeArray($edit->json('values'), 'the edit form values');
    $values['title'] = 'Uhura';
    unset($values['visibility_password']);
    $localized = mustBeArray($edit->json('localizedFields'), 'the localized fields');

    patchJson(
        mustBeString(cp_route('collections.entries.update', ['pages', 'save-publish-observation-health']), 'the update route'),
        array_merge($values, ['_blueprint' => 'basic_page', '_localized' => array_values(array_unique([...array_map(static fn (mixed $field): string => mustBeString($field, 'a localized field'), $localized), 'title']))]),
    )->assertOk();

    $saved = mustBe(Entry::class, EntryFacade::find('save-publish-observation-health'), 'the saved localization');

    expect($saved->get('title'))->toBe('Uhura')
        ->and($saved->published())->toBeFalse();
})->covers(SyncEntryPublishedStatus::class);
