<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\View;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Auth\User;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Permission;
use Statamic\Facades\User as UserFacade;
use Statamic\Fields\Blueprint as StatamicBlueprint;
use Statamic\Fields\Field;
use Statamic\Widgets\Loader as WidgetLoader;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use UAMSWeb\Aether\MediaEmbeds\Console\Commands\SyncHealthTalkEpisodes as SyncHealthTalkEpisodesCommand;
use UAMSWeb\Aether\MediaEmbeds\Http\Controllers\CP\HealthTalkSyncController;
use UAMSWeb\Aether\MediaEmbeds\Jobs\SyncHealthTalkEpisodes;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkClient;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkFeedParser;
use UAMSWeb\Aether\MediaEmbeds\ServiceProvider as MediaEmbedsServiceProvider;
use UAMSWeb\Aether\MediaEmbeds\Widgets\HealthTalkSync;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

/**
 * The UAMS Health Talk sync, its dashboard widget, its permission and its Control
 * Panel route are all `uams-web/aether-media-embeds`'s: the sync since #2329, and
 * the widget, permission and route since #2330 removed the host copies. The site
 * keeps only the source addresses in `config/uams_health_talk.php` and the widget's
 * handle in `config/statamic/cp.php`.
 *
 * These tests pin that the site's settings reach the add-on, and that what editors
 * and role grants already name (the widget handle, the permission handle, the route
 * name) resolve to the add-on's, unchanged. Their subject is the site's wiring and
 * configuration rather than a class in `app/`, so each declares `coversNothing()`.
 *
 * @command  php artisan test --compact tests/Feature/Podcasts/HealthTalkAddonWiringTest.php
 */

/**
 * A private property of a built service, read through reflection.
 */
function healthTalkWiringProperty(object $service, string $property): mixed
{
    return new ReflectionProperty($service, $property)->getValue($service);
}

/**
 * The named route, failing the test when it is not registered.
 */
function healthTalkWiringRoute(string $name): Route
{
    return app('router')->getRoutes()->getByName($name)
        ?? throw new RuntimeException('No route is named '.$name);
}

it('hands the site\'s DoctorPodcasting addresses to the add-on\'s sync', function (): void {
    $client = app(HealthTalkClient::class);
    $parser = app(HealthTalkFeedParser::class);

    // The add-on's own defaults are empty, and an empty feed would schedule nothing
    expect(healthTalkWiringProperty($client, 'feedUrl'))->toBe('https://support.doctorpodcasting.com/podcastfeed/287')
        ->and(healthTalkWiringProperty($client, 'itemUrlPattern'))->toBe('https://support.doctorpodcasting.com/client/uams/item/%s')
        ->and(healthTalkWiringProperty($client, 'timeout'))->toBe(30)
        ->and(healthTalkWiringProperty($parser, 'audioUrlPrefix'))->toBe('https://support.doctorpodcasting.com/')
        ->and(config('uams_health_talk.source.pause_ms'))->toBe(500)
        // The groups the site no longer sets still come from the add-on
        ->and(config('uams_health_talk.speaker_mappings'))->toBe(['global' => 'podcast_speaker_mappings', 'site' => 'default'])
        ->and(config('uams_health_talk.destination.collection'))->toBe('clinical_resources');
})->coversNothing();

it('runs the add-on\'s console command and schedules its job once, daily', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(static fn (Event $event): bool => \is_string($event->description) && str_ends_with($event->description, '\\SyncHealthTalkEpisodes'));

    expect(Artisan::all()['podcasts:sync-health-talk'] ?? null)->toBeInstanceOf(SyncHealthTalkEpisodesCommand::class)
        ->and($events)->toHaveCount(1)
        ->and($events->first()?->description)->toBe(SyncHealthTalkEpisodes::class)
        ->and($events->first()?->expression)->toBe('30 4 * * *');
})->coversNothing();

it('reads the speaker mappings global set through the add-on\'s blueprint, unchanged', function (): void {
    $blueprint = mustBe(StatamicBlueprint::class, Blueprint::find('globals.podcast_speaker_mappings'), 'the speaker mappings blueprint');

    // The fields the stored mappings were saved against, identical to the host copy #2329 removed
    expect($blueprint->contents())->toBe(Yaml::parseFile(base_path('vendor/uams-web/aether-media-embeds/resources/blueprints/globals/podcast_speaker_mappings.yaml')))
        ->and(mustBe(Field::class, $blueprint->field('mappings'), 'the mappings field')->type())->toBe('replicator');
})->coversNothing();

it('registers the run-sync permission under the handle role grants already name', function (): void {
    // The add-on registers it through `Permission::extend()`, which runs when Statamic
    // boots its permission list, as the Control Panel's `BootPermissions` middleware does
    Permission::boot();
    $permission = Permission::get('run uams health talk sync');
    /** @var array{handle: string, label: string, permissions: list<array{value: string}>}|null $group */
    $group = collect(Permission::tree())->firstWhere('handle', 'podcasts');

    expect(MediaEmbedsServiceProvider::HEALTH_TALK_SYNC_PERMISSION)->toBe('run uams health talk sync')
        ->and($permission)->not->toBeNull()
        ->and($permission->label())->toBe('Run the UAMS Health Talk sync')
        ->and($permission->group())->toBe('podcasts')
        ->and($group['label'] ?? null)->toBe('Podcasts')
        // Registered once: a second registration would list the permission twice in the role editor
        ->and(collect($group['permissions'] ?? [])->where('value', 'run uams health talk sync'))->toHaveCount(1);
})->coversNothing();

it('resolves the sync route name to the add-on\'s controller', function (): void {
    $route = healthTalkWiringRoute('statamic.cp.health-talk.sync');

    expect($route->uri())->toBe(config()->string('statamic.cp.route').'/podcasts/health-talk/sync')
        ->and($route->methods())->toBe(['POST'])
        ->and($route->getActionName())->toBe(HealthTalkSyncController::class)
        ->and(cp_route('health-talk.sync'))->toEndWith('/podcasts/health-talk/sync');
})->coversNothing();

it('lists the add-on\'s widget on the dashboard under its handle, for a user who can run the sync', function (): void {
    $user = Mockery::mock(User::class);
    $user->shouldReceive('can')->with('run uams health talk sync')->andReturn(true);
    UserFacade::shouldReceive('current')->andReturn($user);

    $widget = app(WidgetLoader::class)->load('health_talk_sync', []);

    expect(config('statamic.cp.widgets'))->toContain('health_talk_sync')
        ->and($widget)->toBeInstanceOf(HealthTalkSync::class)
        ->and(mustBe(HealthTalkSync::class, $widget, 'the Health Talk widget')->html())->toBeInstanceOf(View::class);
})->coversNothing();

it('renders nothing for a user who cannot run the sync', function (): void {
    $user = Mockery::mock(User::class);
    $user->shouldReceive('can')->with('run uams health talk sync')->andReturn(false);
    UserFacade::shouldReceive('current')->andReturn($user);

    expect(mustBe(HealthTalkSync::class, app(WidgetLoader::class)->load('health_talk_sync', []), 'the Health Talk widget')->html())->toBe('');
})->coversNothing();
