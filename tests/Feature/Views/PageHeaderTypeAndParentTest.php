<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The page header prints the kind of page above the title and the parent page below it, inside
 * the `h1`, for a page template that hands `layout/article` either (UAMS-Web/uams-statamic#2822).
 *
 * Antlers template partials: no backing PHP class, so no mutable PHP surface.
 *
 * @command php artisan test --compact tests/Feature/Views/PageHeaderTypeAndParentTest.php
 */

/**
 * The `h1` of an article handed the given values, with runs of white space folded.
 *
 * @param  array<string, mixed>  $page
 */
function pageHeading(string $titleOptions, array $page): string
{
    $html = (string) Antlers::parse(
        '{{ partial:layout/article :heading_supertitle="kind" :heading_parent_name="parent" :heading_parent_url="parent_url" }}Body{{ /partial:layout/article }}',
        $page + ['title' => 'Cancer', 'title_options' => $titleOptions, 'kind' => null, 'parent' => null, 'parent_url' => null],
        true
    );

    preg_match_all('~<h1.*?</h1>~s', $html, $headings);

    expect($headings[0])->toHaveCount(1);

    return (string) preg_replace('/\s+/', ' ', $headings[0][0] ?? '');
}

dataset('page headers', ['normal', 'graphic']);

it('prints the kind of page and the linked parent', function (string $titleOptions): void {
    expect(pageHeading($titleOptions, ['kind' => 'Area of Expertise', 'parent' => 'Cancer Care', 'parent_url' => '/expertise/cancer-care']))
        ->toBe('<h1><span class="supertitle">Area of Expertise</span><span class="sr-only">:</span> Cancer'
            .' <span class="subtitle"><span class="sr-only">(</span>Part of <a href="/expertise/cancer-care" aria-label="Go to Area of Expertise page for Cancer Care">Cancer Care</a><span class="sr-only">)</span></span></h1>');
})->with('page headers')->coversNothing();

it('prints the kind of page alone', function (string $titleOptions): void {
    expect(pageHeading($titleOptions, ['kind' => 'Clinical Resource']))
        ->toBe('<h1><span class="supertitle">Clinical Resource</span><span class="sr-only">:</span> Cancer</h1>');
})->with('page headers')->coversNothing();

it('gives the parent link no label without a kind of page', function (): void {
    expect(pageHeading('normal', ['parent' => 'Cancer Care', 'parent_url' => '/expertise/cancer-care']))
        ->toContain('Part of <a href="/expertise/cancer-care">Cancer Care</a>');
})->coversNothing();

it('prints a parent that has no address without a link', function (): void {
    expect(pageHeading('normal', ['parent' => 'Cancer Care']))
        ->toBe('<h1>Cancer <span class="subtitle"><span class="sr-only">(</span>Part of Cancer Care<span class="sr-only">)</span></span></h1>');
})->coversNothing();

it('prints the title alone for a page that hands over neither', function (string $titleOptions): void {
    expect(pageHeading($titleOptions, []))->toBe('<h1>Cancer</h1>');
})->with('page headers')->coversNothing();

it('escapes the three values', function (): void {
    expect(pageHeading('normal', ['kind' => '<b>Kind</b>', 'parent' => '<i>Parent</i>', 'parent_url' => '/a"onclick="b']))
        ->toContain('&lt;b&gt;Kind')
        ->toContain('&lt;i&gt;Parent')
        ->toContain('href="/a&quot;onclick=&quot;b"')
        ->toContain('aria-label="Go to &lt;b&gt;Kind&lt;/b&gt; page for &lt;i&gt;Parent&lt;/i&gt;"')
        ->not->toContain('<b>')
        ->not->toContain('<i>');
})->coversNothing();
