<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class);

/**
 * Pins the published `statamic-admin-bar` configuration (UAMS-Web/uams-statamic#2286).
 *
 * @command  php artisan test --compact tests/Feature/Config/AdminBarConfigTest.php
 *
 * Version 1.0.0 injects the bar after the opening `<body>` tag and defaults to the
 * minimal menu. This application places the bar by hand with `{{ admin_bar }}` in
 * `resources/views/layout.antlers.html`. The package skips injection on a page where
 * the tag has rendered, so auto-injection would add a bar only to templates without
 * the tag; it stays off so the bar appears only where a template places it. The mode
 * stays `full` so editors keep the Collections, Taxonomies, Globals and Assets menus.
 *
 * No mutable PHP surface: config-only assertions.
 */
it('keeps the admin bar placed by hand', function (): void {
    // Read the auto-inject switch from the published config
    expect(config('statamic.admin-bar.auto_inject'))->toBeFalse();

    // Assert the layout still carries the manual tag the switch depends on
    expect(file_get_contents(resource_path('views/layout.antlers.html')))->toContain('{{ admin_bar }}');
})->coversNothing();

it('defaults the admin bar to the full menu', function (): void {
    // Read the mode with no environment override in place
    expect(config('statamic.admin-bar.mode'))->toBe('full');
})->coversNothing();
