<?php

declare(strict_types=1);

/**
 * Pins the filter assertNoAppJavaScriptErrors() applies to the JavaScript
 * errors the browser plugin collected (tests/Support/CpSmoke.php): a benign
 * browser notice is dropped and any other error is kept, so it still fails
 * the browser assertion.
 *
 * Since pest-plugin-browser 5.3.0 the errors are read from
 * `Page::javaScriptErrors()` rather than filtered inside the page (#2075), so
 * the filter is plain PHP and is tested here without a browser. It is a test
 * helper, not an `app/` class, so each test declares coversNothing().
 *
 * @command  php artisan test --compact tests/Unit/BrowserJavaScriptErrorFilterTest.php
 */
it('drops a ResizeObserver loop notice', function (): void {
    expect(withoutBenignConsoleMessages([
        'ResizeObserver loop completed with undelivered notifications.',
    ]))->toBe([]);
})->coversNothing();

it('keeps a real error', function (): void {
    expect(withoutBenignConsoleMessages([
        'Uncaught TypeError: Cannot read properties of undefined',
    ]))->toBe(['Uncaught TypeError: Cannot read properties of undefined']);
})->coversNothing();

it('keeps every real error around a benign notice, in order and reindexed', function (): void {
    expect(withoutBenignConsoleMessages([
        'Undefined variable: Statamic',
        'ResizeObserver loop limit exceeded',
        'Uncaught ReferenceError: x is not defined',
    ]))->toBe([
        'Undefined variable: Statamic',
        'Uncaught ReferenceError: x is not defined',
    ]);
})->coversNothing();

it('returns an empty list for no errors', function (): void {
    expect(withoutBenignConsoleMessages([]))->toBe([]);
})->coversNothing();
