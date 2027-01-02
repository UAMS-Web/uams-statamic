<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Tests for resources/views/layout/page-header/_hero-content.antlers.html hero
 * carousel keyboard accessibility (UAMS-Web/uams-statamic-archive#736). A multi-slide hero binds Bootstrap's
 * `data-keyboard` Left/Right arrow handler, but the <section> root was not
 * focusable, so a keyboard user could never reach it. The fix adds `tabindex="0"`
 * to the root, gated on there being more than one slide, so single-slide heroes
 * stay out of the tab order. The visible focus ring lives in hero.scss as a
 * `:focus-visible` rule on the root (an inherently-visual property, so this guards
 * its presence; its appearance is verified by the SCSS build and review).
 *
 * @command php artisan test --compact tests/Feature/Views/HeroCarouselA11yTest.php
 */
/**
 * @return array<string, mixed>
 */
function heroSlide(int $n): array
{
    return [
        'heading' => "Slide $n",
        'body' => "Body $n",
        'button_text' => 'Learn more',
        'button_url' => "https://example.test/$n",
        'image_desktop' => ['url' => "https://img.test/$n.jpg", 'alt' => "Alt $n"],
        'image_tablet' => ['url' => "https://img.test/$n.jpg", 'alt' => "Alt $n"],
        'image_mobile' => ['url' => "https://img.test/$n.jpg", 'alt' => "Alt $n"],
        'background_color' => 'red',
    ];
}

/**
 * @param  array<int, array<string, mixed>>  $slides
 */
function renderHero(array $slides): string
{
    return (string) Antlers::parse('{{ partial:layout/page-header/hero-content }}', [
        'header_hero' => $slides,
    ], true);
}

it('makes a multi-slide hero root focusable so keyboard arrow nav is reachable', function (): void {
    $out = renderHero([heroSlide(1), heroSlide(2)]);

    // The carousel root is rendered and reachable by Tab.
    expect($out)->toContain('aria-label="Hero banner"');
    expect($out)->toContain('tabindex="0"');
    // The keyboard arrow handler it makes reachable is still bound.
    expect($out)->toContain('data-keyboard="true"');
});

it('does not put a single-slide hero in the tab order', function (): void {
    $out = renderHero([heroSlide(1)]);

    // Still a hero, but not focusable (no tabindex) and no keyboard handler.
    expect($out)->toContain('uams-hero-block');
    expect($out)->not->toContain('tabindex');
    expect($out)->not->toContain('data-keyboard');
});

it('gives each slide indicator a button with a name', function (): void {
    $out = renderHero([heroSlide(1), heroSlide(2)]);

    preg_match_all('/<li>\s*<button\b([^>]*)>\s*<\/button>\s*<\/li>/', $out, $indicators);

    expect($indicators[1])->toHaveCount(2);
    expect($indicators[1][0])
        ->toContain('aria-label="Show slide 1 of 2"')
        ->toContain('aria-current="true"')
        ->toContain('data-slide-to="0"')
        ->toContain('class="active"');
    expect($indicators[1][1])
        ->toContain('aria-label="Show slide 2 of 2"')
        ->toContain('aria-current="false"')
        ->toContain('data-slide-to="1"')
        ->not->toContain('class=');
});

it('renders an empty live region for slide changes only when there are slides to change', function (): void {
    expect(renderHero([heroSlide(1), heroSlide(2)]))->toMatch('/<p class="sr-only" aria-live="polite" data-carousel-status><\/p>/');
    expect(renderHero([heroSlide(1)]))->not->toContain('data-carousel-status');
});

it('requests the first slide image first and lets the later ones wait', function (): void {
    preg_match_all('/<img\b[^>]*>/', renderHero([heroSlide(1), heroSlide(2), heroSlide(3)]), $images);

    expect($images[0])->toHaveCount(3);
    expect($images[0][0])->toContain('fetchpriority="high"')->not->toContain('loading=');

    foreach ([$images[0][1], $images[0][2]] as $later) {
        expect($later)->toContain('loading="lazy"')->not->toContain('fetchpriority');
    }
});

it("describes each slide image by its own alt text, then by the asset's", function (): void {
    // The first slide sets the text and the later ones do not, so a value kept
    // from one slide to the next would show here.
    $out = renderHero([
        [...heroSlide(1), 'image_alt_text' => 'Nurse at a "field" desk'],
        heroSlide(2),
        [...heroSlide(3), 'image_alt_text' => ''],
        [...heroSlide(4), 'image_alt_text' => '   '],
    ]);

    preg_match_all('/<img\b[^>]*\balt="([^"]*)"/', $out, $alts);

    expect($alts[1])->toBe(['Nurse at a &quot;field&quot; desk', 'Alt 2', 'Alt 3', 'Alt 4']);
});

it('gives a slide image an empty alt when neither the slide nor the asset has a text', function (): void {
    $slide = heroSlide(1);
    $slide['image_desktop'] = ['url' => 'https://img.test/1.jpg', 'alt' => null];

    expect(renderHero([$slide]))->toMatch('/<img\b[^>]*\balt=""/');
});

it('draws a white focus ring on the slide text and the carousel controls', function (): void {
    $scss = (string) file_get_contents(
        resource_path('scss/bootstrap/uams_2020/uams-supporting/hero.scss')
    );

    // Blue on the slide colors is at most 1.48:1. One declaration for the text
    // container, one for the controls and indicators over the image.
    expect(substr_count($scss, '--uams-focus-ring: #{$white};'))->toBe(2);
});

it('defines a dual-tone keyboard focus ring overlay on the hero root', function (): void {
    $scss = file_get_contents(
        resource_path('scss/bootstrap/uams_2020/uams-supporting/hero.scss')
    );

    // The ring is a :focus-visible::after overlay above the slide, with two
    // stacked inset bands (white outer + dark inner) for >=3:1 contrast on any
    // slide background. Assert the actual declarations — comment-immune, so
    // deleting the rule fails even though a comment also mentions :focus-visible.
    expect($scss)
        ->toContain('&:focus-visible::after {')
        ->toContain('inset 0 0 0 3px $white')
        ->toContain('inset 0 0 0 6px rgba(0, 0, 0, 0.7)')
        ->toContain('pointer-events: none');
});

it('names a slide button by its visible text, then the description or heading', function (array $fields, string $name): void {
    $out = renderHero([[...heroSlide(1), ...mustBeStringKeyed($fields, 'the slide fields')]]);

    preg_match('/<a class="btn btn-white"[^>]*aria-label="([^"]*)"/', $out, $label);

    expect($label[1] ?? null)->toBe($name);
})->with([
    'no description' => [[], 'Learn more: Slide 1'],
    'a description' => [['button_link_description' => 'Trusted by athletes'], 'Learn more: Trusted by athletes'],
    'a description that starts with the text' => [['button_link_description' => 'learn More about care'], 'learn More about care'],
    'a new window, noted last' => [['button_link_description' => 'Trusted by athletes', 'button_target' => true], 'Learn more: Trusted by athletes, opens in new window'],
    'a quotation mark' => [['button_link_description' => 'The "best" care'], 'Learn more: The &quot;best&quot; care'],
]);
