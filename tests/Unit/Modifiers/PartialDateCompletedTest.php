<?php

declare(strict_types=1);

use App\Modifiers\PartialDateCompleted;
use Illuminate\Support\Carbon;
use Statamic\Fields\Value;
use Tests\TestCase;

uses(TestCase::class);

covers(PartialDateCompleted::class);

/**
 * Behavior of the `partial_date_completed` Antlers modifier
 * (app/Modifiers/PartialDateCompleted.php): decide whether a partial-date storage
 * token is complete as of today — present dates count, partial precision (year or
 * year-month, incl. the current year) always counts, and only a fully-specified
 * date strictly after today is excluded. The segment-validation rules live in
 * PartialDateStorageSlots (covered by its own test); this covers the modifier's
 * unwrap/trim/explode/precision decisions, with "now" pinned to noon on 2026-06-05.
 *
 * Mutation: clean without `--covered-only` (#827). The empty-token `=== ''` guard was
 * removed as dead code: an empty or whitespace-only token yields an empty year segment,
 * which already fails isValidYearPart, and the cases above pin that result.
 *
 * @command  php artisan test --compact tests/Unit/Modifiers/PartialDateCompletedTest.php
 */
beforeEach(function (): void {
    config()->set('statamic.system.display_timezone', 'America/Chicago');
    Carbon::setTestNow(Carbon::create(2026, 6, 5, 12, 0, 0, 'America/Chicago'));
});
afterEach(fn () => Carbon::setTestNow());

it('reports whether a partial date is completed as of today', function (mixed $value, bool $expected) {
    expect((new PartialDateCompleted)->index($value, [], []))->toBe($expected);
})->with([
    // ── Original data-provider cases ──
    'empty string is in-progress' => ['', false],
    'non-string is in-progress' => [null, false],
    'invalid year is in-progress' => ['XXXX-05-14', false],
    'past full date is completed' => ['2015-05-14', true],
    'today full date is completed' => ['2026-06-05', true],
    'future full date is excluded' => ['2026-06-06', false],
    'far future full date is excluded' => ['2030-01-01', false],
    'past year-only is completed' => ['2015', true],
    'current year-only is completed' => ['2026', true],
    'future year-only is treated as completed' => ['2030', true],
    'past year-month is completed' => ['2015-05', true],
    'current-year future month is treated as completed' => ['2026-12', true],
    'partial day placeholder is completed' => ['2015-05-XX', true],

    // ── Added: Value unwrap + whitespace trim branches ──
    'a Value-wrapped past date is completed' => [new Value('2015-05-14'), true],
    'whitespace-padded year is completed' => ['  2015  ', true],
    'whitespace-only token is in-progress' => ["  \n  ", false],

    // ── Added: mutation-driven branch coverage ──
    'a non-string array is in-progress' => [['x'], false],
    'invalid year-only token is in-progress' => ['XXXX', false],
    'future date with placeholder day is completed (year-month precision)' => ['2030-01-01-XX', true],
    'future date with placeholder month is completed (year precision)' => ['2030-XX-05', true],
]);

it('takes today from the display time zone, not from UTC (#2506)', function (): void {
    // 9 p.m. on June 5 in Central time, which is June 6 in UTC.
    Carbon::setTestNow(Carbon::parse('2026-06-06 02:00:00', 'UTC'));

    expect((new PartialDateCompleted)->index('2026-06-05', [], []))->toBeTrue()
        ->and((new PartialDateCompleted)->index('2026-06-06', [], []))->toBeFalse();
});
