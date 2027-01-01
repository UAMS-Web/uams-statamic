<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The header brand matches the WordPress one (UAMS-Web/uams-statamic#2855).
 *
 * @command php artisan test --compact tests/Feature/Views/HeaderBrandTest.php
 */
function renderBrand(string $subject): string
{
    return (string) Antlers::parse('{{ partial:layout/header/navbar/brand }}', [
        'site' => ['name' => 'UAMS Example', 'url' => 'https://example.test/', 'handle' => 'default'],
        'uams_multisite_settings' => ['subject' => $subject, 'global_header_logo' => [], 'global_header_site_name' => true],
    ], true);
}

it('names the logo link by the site name', function (): void {
    expect(renderBrand('root'))
        ->toContain('<span class="sr-only">UAMS Example</span>')
        ->not->toContain('Logo of');
})->coversNothing();

it('shows no sub-brand on a root site', function (): void {
    expect(renderBrand('root'))
        ->toContain('no-subbrand')
        ->not->toContain('navbar-subbrand');
})->coversNothing();

it('keeps the sub-brand on a subsite', function (): void {
    expect(renderBrand('department'))
        ->toContain('navbar-subbrand')
        ->not->toContain('no-subbrand');
})->coversNothing();

it('marks the header as a page header', function (): void {
    expect(file_get_contents(resource_path('views/layout/header/_header.antlers.html')))
        ->toContain('itemscope itemtype="https://schema.org/WPHeader"');
})->coversNothing();
