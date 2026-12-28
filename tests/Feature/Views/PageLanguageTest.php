<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Statamic\Facades\Site;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Every full page this site renders names its language (WCAG 3.1.1).
 *
 * A screen reader picks its pronunciation from the `lang` attribute on `<html>`. The password
 * page had none: `uams-web/aether-publishing` shows it for a password-protected entry and uses
 * this site's copy before its own.
 *
 * Each test is marked `coversNothing()`: its subject is a template, not a class.
 *
 * @command php artisan test --compact tests/Feature/Views/PageLanguageTest.php
 */

/**
 * Render the password page as the publishing add-on's gate does.
 */
function renderPasswordPage(): string
{
    return View::make('password_prompt', ['errors' => new ViewErrorBag])->render();
}

it('sets a language on every template that opens an html element', function (): void {
    $pages = [];

    foreach (File::allFiles(resource_path('views')) as $file) {
        if (preg_match('/<html\b.*/i', $file->getContents(), $match) === 1) {
            $pages[str_replace('\\', '/', $file->getRelativePathname())] = $match[0];
        }
    }

    // The known pages first, so a search that finds nothing cannot pass.
    expect($pages)->toHaveKeys(['layout.antlers.html', 'password_prompt.blade.php', 'pdf/news_release.antlers.html']);

    $missing = array_filter($pages, fn (string $tag): bool => preg_match('/\blang="[^"]+"/', $tag) !== 1);

    expect($missing)->toBe([]);
})->coversNothing();

it('gives the password page the language of the current site', function (string $locale, string $language): void {
    Site::setSites(['default' => ['name' => 'Example', 'url' => '/', 'locale' => $locale]]);

    expect(renderPasswordPage())->toContain('<html lang="'.$language.'">');
})->with([
    'the main site' => ['en_US', 'en'],
    'a site in another language' => ['es_US', 'es'],
])->coversNothing();
