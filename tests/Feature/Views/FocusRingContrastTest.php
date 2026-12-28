<?php

declare(strict_types=1);

/**
 * Tests the color and reach of the site's keyboard focus ring (#2542, WCAG 1.4.11).
 *
 * The ring is brand blue, which is 1.0:1 to 1.48:1 on the colored page-builder
 * blocks, so those set `--uams-focus-ring` to white. Buttons get the ring because
 * Bootstrap's own glow is below 3:1. Each ratio is computed here from the color
 * variables, so a changed color that no longer reaches 3:1 fails.
 *
 * @command php artisan test --compact tests/Feature/Views/FocusRingContrastTest.php
 */

/**
 * A stylesheet from the site's supporting styles, without its comment lines, so a
 * comment that mentions a rule cannot satisfy an assertion about it.
 */
function focusRingScss(string $file): string
{
    $scss = file_get_contents(dirname(__DIR__, 3).'/resources/scss/bootstrap/uams_2020/uams-supporting/'.$file);

    return str_replace("\r\n", "\n", (string) preg_replace('~^\s*//.*$\R?~m', '', (string) $scss));
}

/**
 * The hex value of a color variable, following variables that name another one.
 */
function focusRingColor(string $variable): string
{
    preg_match('~^\$'.preg_quote($variable, '~').':\s*([^;]+);~m', focusRingScss('variables.scss'), $match);
    $value = trim($match[1] ?? '');

    return str_starts_with($value, '$') ? focusRingColor(substr($value, 1)) : $value;
}

/**
 * Relative luminance of a hex color, as WCAG 2.1 defines it.
 */
function focusRingLuminance(string $hex): float
{
    $hex = ltrim($hex, '#');
    $hex = strlen($hex) === 3 ? (string) preg_replace('/(.)/', '$1$1', $hex) : $hex;

    $channels = array_map(static function (string $pair): float {
        $channel = hexdec($pair) / 255;

        return $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
    }, str_split($hex, 2));

    return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
}

/**
 * Contrast ratio of two hex colors, as WCAG 2.1 defines it.
 */
function focusRingContrast(string $first, string $second): float
{
    $luminances = [focusRingLuminance($first), focusRingLuminance($second)];

    return (max($luminances) + 0.05) / (min($luminances) + 0.05);
}

it('gives every button the focus ring', function (): void {
    expect(focusRingScss('buttons.scss'))->toMatch('~^\.btn \{[^{}]*@include uams-focus-visible\(\);\s*\}~m');
})->coversNothing();

it('draws the ring in white on colored blocks and in brand blue on light ones', function (): void {
    $scss = focusRingScss('uams-modules.scss');

    expect($scss)
        ->toMatch('~\.item\.bg-orange \{\s*--uams-focus-ring: #\{\$white\};~')
        ->toMatch('~\.item\.bg-gray \{\s*--uams-focus-ring: #\{\$uams-focus-ring\};~');
})->coversNothing();

it('draws the ring in white in the campus alert banner', function (): void {
    expect(focusRingScss('uams-alert.scss'))->toMatch('~^#uamsalert-alert-message \{\s*--uams-focus-ring: #\{\$white\};~m');
})->coversNothing();

it('reaches 3:1 with a white ring on each dark background', function (string $variable): void {
    expect(focusRingContrast('#ffffff', focusRingColor($variable)))->toBeGreaterThanOrEqual(3.0);
})->with([
    'bg-black', 'bg-red', 'bg-blue', 'bg-green', 'bg-teal', 'bg-eggplant', 'bg-orange', 'red-special', 'gray-600',
])->coversNothing();

it('reaches 3:1 with the brand ring on each light background', function (string $variable): void {
    preg_match('~^\$uams-focus-ring:\s*\$([a-z-]+)~m', focusRingScss('mixins/_focus.scss'), $ring);

    expect(focusRingContrast(focusRingColor($ring[1] ?? ''), focusRingColor($variable)))->toBeGreaterThanOrEqual(3.0);
})->with(['bg-white', 'bg-gray'])->coversNothing();
