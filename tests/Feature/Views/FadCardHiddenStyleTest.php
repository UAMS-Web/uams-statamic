<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The filter hides a card with the `hidden` attribute, which Bootstrap's `.d-flex` overrides
 * unless the theme says otherwise (UAMS-Web/uams-statamic#2830). Compilation is verified by
 * `npm run build`.
 *
 * @command  php artisan test --compact tests/Feature/Views/FadCardHiddenStyleTest.php
 */
it('keeps a filtered-out card hidden over a display utility', function (): void {
    $scss = File::get(resource_path('scss/bootstrap/uams_2020/uams-supporting/fad-card.scss'));
    $theme = File::get(resource_path('scss/bootstrap/uams_2020/style.scss'));

    expect($scss)->toMatch('/\[data-fad-card\]\[hidden\]\s*\{\s*display:\s*none\s*!important;\s*\}/')
        ->and($theme)->toContain('@import "uams-supporting/fad-card";');
})->coversNothing();
