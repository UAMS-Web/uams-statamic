<?php

declare(strict_types=1);

use App\Providers\EmailBuilderServiceProvider;
use App\Services\EmailBuilder\Content\LiveWhaleEventsSource;
use App\Services\EmailBuilder\Content\NewsSource;
use App\Services\EmailBuilder\Content\PeopleSource;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Statamic\Fields\Field;
use Tests\Support\EmailCampaignFixtures as Campaigns;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\Fieldtypes\EmailContent;

/**
 * A campaign lists the next events of a calendar group, and compiles without the calendar (#2427).
 *
 * @command php artisan test --compact tests/Feature/EmailBuilder/LiveWhaleEventsSourceTest.php
 */
uses(StacheIsolatedTestCase::class);
covers(LiveWhaleEventsSource::class, EmailBuilderServiceProvider::class);

/**
 * A row as the calendar's JSON feed writes it.
 *
 * @param  array<string, mixed>  $values
 * @return array<string, mixed>
 */
function emailEventRow(int $id, array $values = []): array
{
    return [
        'id' => $id,
        'title' => "Event {$id}",
        'url' => "https://calendar.uams.edu/bridge/event/{$id}",
        'date_iso' => '2026-12-28T18:30:00-06:00',
        'is_all_day' => null,
        'is_canceled' => null,
        'location' => null,
        'location_title' => null,
        'description' => null,
        ...$values,
    ];
}

/**
 * Collect what is logged about the calendar from here on.
 *
 * @return ArrayObject<int, array{string, array<mixed>}> Each record's level and context.
 */
function emailEventLog(): ArrayObject
{
    /** @var ArrayObject<int, array{string, array<mixed>}> $records */
    $records = new ArrayObject;
    Log::listen(function (MessageLogged $record) use ($records): void {
        if (str_contains((string) $record->message, 'LiveWhale')) {
            $records[] = [$record->level, $record->context];
        }
    });

    return $records;
}

beforeEach(function (): void {
    Campaigns::sites();
    Cache::flush();
    Http::preventStrayRequests();
});

it('lists a group\'s events once each, in order, with when and where', function (): void {
    Http::fake(['calendar.uams.edu/*' => Http::response([
        emailEventRow(1, ['title' => 'Women &amp; Infants', 'location' => 'Deck 5', 'description' => '<p>Bring a <b>scanner</b>.</p>']),
        emailEventRow(2, ['is_all_day' => 1, 'date_iso' => '2026-12-29T00:00:00-06:00']),
        emailEventRow(2, ['is_all_day' => 1, 'date_iso' => '2026-12-30T00:00:00-06:00']),
        emailEventRow(3, ['location' => 'Deck 5', 'location_title' => 'Sickbay']),
        emailEventRow(4),
    ])]);

    $selection = Campaigns::select('email_events', 'spock', ['calendar_group' => " Women & Infants' Health "]);

    expect(array_keys($selection->items))->toBe([0, 1, 2])
        ->and(array_column($selection->items, 'url'))->toBe([
            'https://calendar.uams.edu/bridge/event/1',
            'https://calendar.uams.edu/bridge/event/2',
            'https://calendar.uams.edu/bridge/event/3',
        ])
        ->and($selection->items[0]->title)->toBe('Women & Infants')
        ->and($selection->items[0]->summary)->toBe('Bring a scanner.')
        ->and(array_column($selection->items, 'meta'))->toBe([
            'December 28, 2026, 6:30 PM, Deck 5',
            'December 29, 2026',
            'December 28, 2026, 6:30 PM, Sickbay',
        ]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://calendar.uams.edu/live/json/events/group/Women%20%26%20Infants%27%20Health/max/100'
        && $request->hasHeader('Accept', 'application/json'));
});

it('leaves out a row it cannot show', function (mixed $row): void {
    Http::fake(['*' => Http::response([$row, emailEventRow(9)])]);

    expect(Campaigns::urls('email_events', 'spock', ['calendar_group' => 'Bridge']))->toBe(['https://calendar.uams.edu/bridge/event/9']);
})->with([
    'canceled' => [emailEventRow(1, ['is_canceled' => 1])],
    'untitled' => [emailEventRow(1, ['title' => null])],
    'relative address' => [emailEventRow(1, ['url' => '/bridge/event/1'])],
    'no address' => [emailEventRow(1, ['url' => null])],
    'no date' => [emailEventRow(1, ['date_iso' => null])],
    'empty date' => [emailEventRow(1, ['date_iso' => ''])],
    'unreadable date' => [emailEventRow(1, ['date_iso' => 'someday soon'])],
    'not a row' => ['Event'],
]);

it('lists as many as the set asks for', function (): void {
    Http::fake(['*' => Http::response(array_map(emailEventRow(...), range(1, 12)))]);

    expect(Campaigns::urls('email_events', 'spock', ['calendar_group' => 'Bridge', 'limit' => 5]))->toHaveCount(5);
});

it('asks for nothing until a group is named', function (mixed $group): void {
    Http::fake();

    expect(Campaigns::select('email_events', 'spock', ['calendar_group' => $group])->items)->toBe([]);
    Http::assertNothingSent();
})->with([null, '', '  ', [['Bridge']]]);

it('compiles a campaign with the events, linked to the calendar', function (): void {
    Http::fake(['*' => Http::response([emailEventRow(1, ['title' => 'Phaser Clinic'])])]);

    expect(Campaigns::compile('email_events', 'spock', ['calendar_group' => 'Bridge']))
        ->toContain('Phaser Clinic')
        ->toContain('https://calendar.uams.edu/bridge/event/1')
        ->toContain('December 28, 2026, 6:30 PM');
});

it('still compiles a campaign when the calendar cannot be read, and says why in the log', function (Closure $answer, string $reason): void {
    $log = emailEventLog();
    Http::fake(['*' => $answer]);

    expect(Campaigns::compile('email_events', 'spock', ['calendar_group' => 'Bridge']))->toContain('</html>');

    expect($log->getArrayCopy())->toBe([['warning', ['group' => 'Bridge', 'reason' => $reason]]]);
})->with([
    'unreachable' => [fn (): Closure => fn () => throw new ConnectionException('timed out'), 'timed out'],
    'an error' => [fn (): Closure => fn () => Http::response([emailEventRow(1)], 503), 'HTTP 503'],
    'not JSON' => [fn (): Closure => fn () => Http::response('<html></html>'), 'HTTP 200'],
]);

it('compiles a campaign when the group has no events, and logs nothing', function (): void {
    $log = emailEventLog();
    Http::fake(['*' => Http::response([])]);

    expect(Campaigns::compile('email_events', 'spock', ['calendar_group' => 'Bridge']))->toContain('</html>');
    expect($log)->toHaveCount(0);
});

it('keeps a feed it read for five minutes, and tries a failed one again', function (): void {
    $this->freezeTime();
    Http::fakeSequence('*')->pushStatus(500)->push([emailEventRow(1)])->push([emailEventRow(2)]);
    $urls = fn (): array => Campaigns::urls('email_events', 'spock', ['calendar_group' => 'Bridge']);

    expect($urls())->toBe([])
        ->and($urls())->toBe(['https://calendar.uams.edu/bridge/event/1'])
        ->and($urls())->toBe(['https://calendar.uams.edu/bridge/event/1']);

    $this->travel(299)->seconds();
    expect($urls())->toBe(['https://calendar.uams.edu/bridge/event/1']);
    $this->travel(1)->seconds();
    expect($urls())->toBe(['https://calendar.uams.edu/bridge/event/2']);
});

it('waits only seconds for the calendar, and keeps its answer under a key of its own', function (): void {
    $waits = [];
    Http::fake(function (Request $request, array $options) use (&$waits): PromiseInterface {
        $waits = [$options['connect_timeout'] ?? null, $options['timeout'] ?? null];

        return Http::response([emailEventRow(1)]);
    });

    expect(Campaigns::urls('email_events', 'spock', ['calendar_group' => 'Bridge']))->toHaveCount(1)
        ->and($waits)->toBe([3, 8])
        ->and(Cache::has('email_builder.livewhale.'.hash('sha256', 'Bridge')))->toBeTrue();
});

it('keeps each group\'s feed apart', function (): void {
    Http::fake([
        '*/group/Bridge/*' => Http::response([emailEventRow(1)]),
        '*/group/Sickbay/*' => Http::response([emailEventRow(2)]),
    ]);

    expect(Campaigns::urls('email_events', 'spock', ['calendar_group' => 'Bridge']))->toBe(['https://calendar.uams.edu/bridge/event/1'])
        ->and(Campaigns::urls('email_events', 'spock', ['calendar_group' => 'Sickbay']))->toBe(['https://calendar.uams.edu/bridge/event/2']);
});

it('offers editors the events set, with a required group', function (): void {
    $field = new Field('email_builder', ['type' => 'email_content']);
    $fieldtype = new EmailContent;
    $fieldtype->setField($field);
    $sets = collect((array) $fieldtype->config('sets'))->pluck('sets')->collapse();

    expect(app(ContentSources::class)->find('email_events'))->toBeInstanceOf(LiveWhaleEventsSource::class)
        ->and(data_get($sets->all(), 'email_events.fields.0.handle'))->toBe('calendar_group')
        ->and(data_get($sets->all(), 'email_events.fields.0.field'))->toHaveKeys(['display', 'instructions'])
        ->and(data_get($sets->all(), 'email_events.fields.0.field.type'))->toBe('text')
        ->and(data_get($sets->all(), 'email_events.fields.0.field.validate'))->toBe(['required']);
});

it('lists by the site\'s own source in every content set', function (): void {
    $sources = app(ContentSources::class);

    expect($sources->find('email_news'))->toBeInstanceOf(NewsSource::class)
        ->and($sources->find('email_people'))->toBeInstanceOf(PeopleSource::class)
        ->and($sources->find('email_events'))->toBeInstanceOf(LiveWhaleEventsSource::class);
});
