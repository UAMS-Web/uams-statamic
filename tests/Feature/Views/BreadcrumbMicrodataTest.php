<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The breadcrumb microdata is spelled as the WordPress site spells it
 * (UAMS-Web/uams-statamic#2860).
 *
 * @command php artisan test --compact tests/Feature/Views/BreadcrumbMicrodataTest.php
 */
function renderCrumb(bool $current): string
{
    return (string) Antlers::parse('{{ partial:layout/breadcrumbs/item title="Care" url="/care" }}', [
        'is_current' => $current,
    ], true);
}

it('names the item properties in their short form', function (): void {
    $linked = renderCrumb(false);

    expect($linked)
        ->toContain('itemprop="itemListElement"')
        ->toContain('itemtype="https://schema.org/ListItem"')
        ->toContain('itemprop="item" itemscope itemtype="http://schema.org/WebPage"')
        ->toContain('itemprop="name"')
        ->toContain('<meta itemprop="position" content="1" />')
        ->not->toContain('itemprop="https://');

    expect(renderCrumb(true))->toContain('itemprop="name"')->not->toContain('itemprop="item"');
})->coversNothing();

it('marks the list as a breadcrumb list without naming it as a property', function (): void {
    $template = file_get_contents(resource_path('views/layout/breadcrumbs/_breadcrumbs.antlers.html'));

    expect($template)->toContain('<ol class="breadcrumb" itemscope itemtype="https://schema.org/BreadcrumbList">');
})->coversNothing();
