<?php

declare(strict_types=1);

use App\Support\Dates\DisplayDate;
use Illuminate\Support\Carbon;
use Statamic\Entries\Entry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Blueprint;
use Statamic\Fields\Value;
use Tests\TestCase;

uses(TestCase::class);

covers(DisplayDate::class);

/**
 * The day a stored date is shown as.
 *
 * @command  php artisan test --compact tests/Feature/Support/DisplayDateTest.php
 */
beforeEach(function (): void {
    config(['statamic.system.display_timezone' => 'America/Chicago']);
});

/**
 * An entry's `date` as Antlers holds it in the page's data.
 *
 * @param  array<string, mixed>|null  $field  The blueprint's `date` field, or null when it has none.
 */
function displayDateEntryValue(?string $published, ?array $field): Value
{
    $date = $published === null ? null : Carbon::parse($published, 'UTC');

    $entry = Mockery::mock(Entry::class, [
        'date' => $date,
        'blueprint' => Blueprint::makeFromFields($field === null ? [] : ['date' => $field]),
    ]);

    return new Value($date, 'date', null, $entry);
}

it('moves a stored time to the display time zone', function (): void {
    $date = DisplayDate::from(new DateTimeImmutable('2026-01-15 01:30:00', new DateTimeZone('UTC')));

    expect($date->format('Y-m-d H:i:s T'))->toBe('2026-01-14 19:30:00 CST');
});

it('leaves a date without a time on its day', function (): void {
    $date = DisplayDate::from(new DateTimeImmutable('2026-01-15', new DateTimeZone('UTC')));

    expect($date->format('Y-m-d H:i:s e'))->toBe('2026-01-15 00:00:00 UTC');
});

it('does not change the date it is given', function (): void {
    $stored = new DateTime('2026-01-15 01:30:00', new DateTimeZone('UTC'));

    DisplayDate::from($stored);

    expect($stored->format('Y-m-d H:i:s e'))->toBe('2026-01-15 01:30:00 UTC');
});

it('reads midnight UTC as a time when the entry always stores one', function (string $published, string $shown): void {
    $entryDate = displayDateEntryValue($published, ['type' => 'date', 'time_enabled' => true]);

    expect(DisplayDate::from(Carbon::parse($published, 'UTC'), $entryDate)->format('Y-m-d H:i T'))->toBe($shown);
})->with([
    '6 p.m. in winter' => ['2026-01-16 00:00:00', '2026-01-15 18:00 CST'],
    '7 p.m. in summer' => ['2026-07-16 00:00:00', '2026-07-15 19:00 CDT'],
]);

it('leaves midnight UTC on its day when the entry does not say it is a time', function (?string $published, ?array $field): void {
    /** @var array<string, mixed>|null $field */
    $date = DisplayDate::from(Carbon::parse('2026-01-16', 'UTC'), displayDateEntryValue($published, $field));

    expect($date->format('Y-m-d H:i e'))->toBe('2026-01-16 00:00 UTC');
})->with([
    'the time is turned off' => ['2026-01-16', ['type' => 'date', 'time_enabled' => false]],
    'the blueprint has no date field' => ['2026-01-16', null],
    'the field is not a date field' => ['2026-01-16', ['type' => 'text', 'time_enabled' => true]],
    'it is another date of the entry' => ['2026-01-20 15:00:00', ['type' => 'date', 'time_enabled' => true]],
    'the entry has no date' => [null, ['type' => 'date', 'time_enabled' => true]],
]);

it('leaves midnight UTC on its day when it does not come from an entry', function (mixed $entryDate): void {
    $date = DisplayDate::from(Carbon::parse('2026-01-16', 'UTC'), $entryDate);

    expect($date->format('Y-m-d H:i e'))->toBe('2026-01-16 00:00 UTC');
})->with([
    'a value without an entry' => [new Value('2026-01-16', 'date')],
    'a bare date' => [Carbon::parse('2026-01-16', 'UTC')],
]);

it('leaves midnight UTC on its day when the entry has no blueprint', function (): void {
    $date = Carbon::parse('2026-01-16', 'UTC');
    $entry = Mockery::mock(Entry::class, ['date' => $date, 'blueprint' => null]);

    expect(DisplayDate::from($date, new Value($date, 'date', null, $entry))->format('Y-m-d'))->toBe('2026-01-16');
});

it('prints a post published at 6 p.m. Central on that day', function (string $template, string $printed): void {
    $output = Antlers::parse(
        $template,
        [
            'geographic_location' => [['dateline' => 'LITTLE ROCK, Ark.']],
            'date' => displayDateEntryValue('2026-03-06 00:00:00', ['type' => 'date', 'time_enabled' => true]),
        ],
        true
    );

    expect((string) $output)->toBe($printed);
})->with([
    'the modifier' => ['{{ date | ap_style_date }}', 'March 5, 2026'],
    'the dateline' => ['{{ dateline }}', 'LITTLE ROCK, Ark. (March 5, 2026)'],
]);
