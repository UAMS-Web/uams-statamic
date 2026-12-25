<?php

declare(strict_types=1);

use App\Providers\HealthTalkServiceProvider;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Permission;
use Statamic\Fields\Blueprint as StatamicBlueprint;
use Statamic\Fields\Field;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use UAMSWeb\Aether\MediaEmbeds\Console\Commands\SyncHealthTalkEpisodes as SyncHealthTalkEpisodesCommand;
use UAMSWeb\Aether\MediaEmbeds\Http\Controllers\CP\HealthTalkSyncController;
use UAMSWeb\Aether\MediaEmbeds\Jobs\SyncHealthTalkEpisodes;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkClient;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkFeedParser;

uses(TestCase::class);

covers(HealthTalkServiceProvider::class);

/**
 * `HealthTalkServiceProvider` registers the permission that runs the Health Talk
 * sync and the Control Panel route the dashboard widget posts to
 * (UAMS-Web/uams-statamic#871, UAMS-Web/uams-statamic-archive#1803).
 *
 * The sync itself, its command, job, schedule and speaker-mappings blueprint, are
 * `uams-web/aether-media-embeds`'s since #2329. The site keeps only the source
 * addresses in `config/uams_health_talk.php`, and the tests below pin that those
 * reach the add-on and that its command and schedule are the ones that run.
 *
 * @command  php artisan test --compact tests/Feature/Providers/HealthTalkServiceProviderTest.php
 */

/**
 * A private property of a built service, read through reflection.
 */
function healthTalkProviderProperty(object $service, string $property): mixed
{
    return new ReflectionProperty($service, $property)->getValue($service);
}

/**
 * The named route, failing the test when it is not registered.
 */
function healthTalkProviderRoute(string $name): Route
{
    return app('router')->getRoutes()->getByName($name)
        ?? throw new RuntimeException('No route is named '.$name);
}

it('hands the site\'s DoctorPodcasting addresses to the add-on\'s sync', function (): void {
    $client = app(HealthTalkClient::class);
    $parser = app(HealthTalkFeedParser::class);

    // The add-on's own defaults are empty, and an empty feed would schedule nothing
    expect(healthTalkProviderProperty($client, 'feedUrl'))->toBe('https://support.doctorpodcasting.com/podcastfeed/287')
        ->and(healthTalkProviderProperty($client, 'itemUrlPattern'))->toBe('https://support.doctorpodcasting.com/client/uams/item/%s')
        ->and(healthTalkProviderProperty($client, 'timeout'))->toBe(30)
        ->and(healthTalkProviderProperty($parser, 'audioUrlPrefix'))->toBe('https://support.doctorpodcasting.com/')
        ->and(config('uams_health_talk.source.pause_ms'))->toBe(500)
        // The groups the site no longer sets still come from the add-on
        ->and(config('uams_health_talk.speaker_mappings'))->toBe(['global' => 'podcast_speaker_mappings', 'site' => 'default'])
        ->and(config('uams_health_talk.destination.collection'))->toBe('clinical_resources');
});

it('runs the add-on\'s console command and schedules its job once, daily', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(static fn (Event $event): bool => \is_string($event->description) && str_ends_with($event->description, '\\SyncHealthTalkEpisodes'));

    expect(Artisan::all()['podcasts:sync-health-talk'] ?? null)->toBeInstanceOf(SyncHealthTalkEpisodesCommand::class)
        ->and($events)->toHaveCount(1)
        ->and($events->first()?->description)->toBe(SyncHealthTalkEpisodes::class)
        ->and($events->first()?->expression)->toBe('30 4 * * *');
});

it('reads the speaker mappings global set through the add-on\'s blueprint, unchanged', function (): void {
    $blueprint = mustBe(StatamicBlueprint::class, Blueprint::find('globals.podcast_speaker_mappings'), 'the speaker mappings blueprint');

    // The fields the stored mappings were saved against, identical to the host copy #2329 removed
    expect($blueprint->contents())->toBe(Yaml::parseFile(base_path('vendor/uams-web/aether-media-embeds/resources/blueprints/globals/podcast_speaker_mappings.yaml')))
        ->and(mustBe(Field::class, $blueprint->field('mappings'), 'the mappings field')->type())->toBe('replicator');
});

it('registers the run-sync permission, labeled, in the Podcasts group', function (): void {
    $permission = Permission::get(HealthTalkServiceProvider::PERMISSION);
    /** @var array{handle: string, label: string}|null $group */
    $group = collect(Permission::tree())->firstWhere('handle', 'podcasts');

    expect(HealthTalkServiceProvider::PERMISSION)->toBe('run uams health talk sync')
        ->and($permission)->not->toBeNull()
        ->and($permission->label())->toBe('Run the UAMS Health Talk sync')
        ->and($permission->group())->toBe('podcasts')
        ->and($group['label'] ?? null)->toBe('Podcasts');
});

it('adds the Control Panel route the widget posts to', function (): void {
    $route = healthTalkProviderRoute('statamic.cp.health-talk.sync');

    expect($route->uri())->toBe(config()->string('statamic.cp.route').'/podcasts/health-talk/sync')
        ->and($route->methods())->toBe(['POST'])
        // `uams-web/aether-media-embeds` registers the same route name, and its route answers since #2325
        ->and($route->getActionName())->toBe(HealthTalkSyncController::class);
});
