<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Statamic\Addons\Manifest;
use Statamic\Facades\Antlers;
use Tests\TestCase;
use UAMSWeb\Aether\Passcal\ServiceProvider as PasscalServiceProvider;
use UAMSWeb\Aether\Passcal\Tags\Passcal;

uses(TestCase::class);

/**
 * Tests that the site serves `{{ passcal:events }}` from `uams-web/aether-passcal` (#1735).
 *
 * The add-on owns the tag's behavior and tests it; these tests pin only that the
 * site discovers the add-on and that a template can call the tag. Each render
 * reads a faked PassCal feed, and the array cache store keeps one test's feed
 * out of the next.
 *
 * @command  php artisan test --compact tests/Feature/Tags/PasscalEventsTagTest.php
 */
beforeEach(function (): void {
    // Keep fetched feeds in memory for this test only
    config(['cache.default' => 'array']);
});

it('discovers the PassCal add-on and registers its provider', function (): void {
    // Read the add-on manifest Statamic builds from the installed packages
    $manifest = app(Manifest::class)->manifest;

    $entry = mustBeArray(mustBeArray($manifest, 'the add-on manifest')['uams-web/aether-passcal'] ?? null, 'the PassCal manifest entry');

    expect($manifest)->toHaveKey('uams-web/aether-passcal')
        ->and($entry['namespace'] ?? null)->toBe('UAMSWeb\\Aether\\Passcal')
        ->and(app()->getProviders(PasscalServiceProvider::class))->not->toBeEmpty();
});

it('registers the passcal tag to the add-on class', function (): void {
    // Read Statamic's tag registry
    $tags = app('statamic.tags');

    expect($tags['passcal'] ?? null)->toBe(Passcal::class);
});

it('renders the events a template asks the feed for', function (): void {
    // Serve one event for the group the template names
    Http::fake([
        'calendar.uams.edu/live/json/events/group/Starfleet*' => Http::response([
            ['title' => 'Bridge drill with James Kirk', 'date' => 'Monday'],
        ]),
    ]);

    // Render the tag as a trusted template, which is what runs tags
    $out = (string) Antlers::parse(
        '{{ passcal:events group="Starfleet" max="1" }}{{ events }}[{{ title }}|{{ date }}]{{ /events }}{{ /passcal:events }}',
        [],
        true,
    );

    expect($out)->toBe('[Bridge drill with James Kirk|Monday]');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://calendar.uams.edu/live/json/events/group/Starfleet/max/1');
});

it('renders a different feed differently, so the output comes from the tag', function (): void {
    // Serve a different event, and none for anything else
    Http::fake([
        'calendar.uams.edu/live/json/events/group/Engineering*' => Http::response([
            ['title' => 'Warp core review with Montgomery Scott', 'date' => 'Tuesday'],
        ]),
        '*' => Http::response([], 500),
    ]);

    // Render the same template against the second group
    $out = (string) Antlers::parse(
        '{{ passcal:events group="Engineering" }}{{ events }}[{{ title }}|{{ date }}]{{ /events }}{{ if no_results }}none{{ /if }}{{ /passcal:events }}',
        [],
        true,
    );

    expect($out)->toBe('[Warp core review with Montgomery Scott|Tuesday]');
});

it('renders no events and flags no_results when the feed fails', function (): void {
    // Fail every feed request
    Http::fake(['*' => Http::response('', 503)]);

    // Render the tag with an empty-state branch
    $out = (string) Antlers::parse(
        '{{ passcal:events group="Medical" }}{{ events }}[{{ title }}]{{ /events }}{{ if no_results }}none{{ /if }}{{ /passcal:events }}',
        [],
        true,
    );

    expect($out)->toBe('none');
});
