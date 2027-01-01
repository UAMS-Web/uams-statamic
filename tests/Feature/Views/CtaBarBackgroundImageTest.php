<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\Blink;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Coverage for UAMS-Web/uams-statamic#1585: a Call-to-Action Bar whose "Use a background
 * image?" toggle (`background_image_query`) is off renders, instead of failing the
 * partial's `$block_valid` check and producing no markup. The partial is served by
 * `uams-web/aether-page-builder`, which carries the fix from v0.4.1
 * (UAMS-Web/aether-page-builder#58); this file renders it from the site so the locked
 * release is what is exercised.
 *
 * The three cases bound the toggle on both sides: off renders without a background
 * style block, on with no image still renders nothing, and on with an image renders
 * with the style block.
 *
 * Each test is marked `coversNothing()`: its subject is an Antlers partial served by a
 * package, not a class in `app/`.
 *
 * @command  php artisan test --compact tests/Feature/Views/CtaBarBackgroundImageTest.php
 */
beforeEach(fn () => Blink::flush());

/**
 * A CTA bar scope with every required field set and no call-to-action link.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ctaBarScope(array $overrides = []): array
{
    return array_merge([
        'block_heading' => 'Visit Us',
        'body' => [
            ['type' => 'text', 'text' => '<p>Open every weekday.</p>'],
        ],
        'action_type' => 'none',
        'layout' => 'cta-bar-centered',
        'size' => 'normal',
        'background_color' => 'bg-auto',
    ], $overrides);
}

/**
 * Render the CTA bar partial with the given scope.
 *
 * @param  array<string, mixed>  $scope
 */
function renderCtaBar(array $scope): string
{
    return trim((string) Antlers::parse('{{ partial:page_builder/uamsweb_block_cta }}', $scope, true));
}

it('renders a CTA bar whose background-image toggle is off, without a background style block', function (): void {
    $html = renderCtaBar(ctaBarScope(['background_image_query' => false]));

    expect($html)
        ->toMatch('#<h2 id="module-\d+-title">Visit&nbsp;Us</h2>#')
        ->toContain('cta-bar')
        ->not->toContain('<style');
})->coversNothing();

it('renders nothing for a CTA bar whose toggle is on and has no image', function (): void {
    $html = renderCtaBar(ctaBarScope(['background_image_query' => true]));

    expect($html)->toBe('');
})->coversNothing();

it('renders a CTA bar whose toggle is on and has an image, with its background style block', function (): void {
    $html = renderCtaBar(ctaBarScope([
        'background_image_query' => true,
        'background_image' => ['url' => '/x.jpg'],
    ]));

    expect($html)
        ->toMatch('#<h2 id="module-\d+-title">Visit&nbsp;Us</h2>#')
        ->toContain('<style')
        ->toContain('--bg-xxs:');
})->coversNothing();
