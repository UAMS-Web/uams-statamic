<?php

declare(strict_types=1);

use App\Modifiers\FormatPhone;
use Tests\TestCase;

uses(TestCase::class);

covers(FormatPhone::class);

/**
 * Pin national and international display, fallbacks, and input normalization.
 *
 * @command  php artisan test --compact tests/Feature/Modifiers/FormatPhoneTest.php
 */
it('formats E.164 phone numbers for display', function (mixed $value, array $params, string $expected) {
    expect((new FormatPhone)->index($value, $params, []))->toBe($expected);
})->with([
    'US national (default)' => ['+15016868998', [], '501-686-8998'],
    'trims an unparseable number before returning it' => [' not a number ', [], 'not a number'],
    'US national explicit' => ['+15016868998', ['national'], '501-686-8998'],
    'US international' => ['+15016868998', ['international'], '+1 501-686-8998'],
    'US with the area code in parentheses' => ['+15016868998', ['parenthesized'], '(501) 686-8998'],
    'parentheses leave an unparsed number alone' => ['not a number', ['parenthesized'], 'not a number'],
    'mode is case-insensitive' => ['+15016868998', ['INTERNATIONAL'], '+1 501-686-8998'],
    'unknown mode falls back to national' => ['+15016868998', ['postal'], '501-686-8998'],
    'empty string yields empty' => ['', [], ''],
    'whitespace-only yields empty' => ['   ', [], ''],
    'non-scalar yields empty' => [[], [], ''],
    'integer scalar is stringified then left unparsed' => [15016868998, [], '15016868998'],
    'non-scalar mode falls back to national' => ['+15016868998', [['international']], '501-686-8998'],
    'integer mode is stringified then falls back' => ['+15016868998', [1], '501-686-8998'],
]);
