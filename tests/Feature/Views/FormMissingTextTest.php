<?php

declare(strict_types=1);

use App\Tags\FormData;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Antlers;
use Tests\Support\ThrowawayRoot;
use Tests\TestCase;

uses(TestCase::class);

covers(FormData::class);

/**
 * A form with no heading or description prints nothing for them
 * (UAMS-Web/uams-statamic#2836). The templates are `uams-web/aether-page-builder`'s, and they
 * print whatever the app's `form_data` tag returns.
 *
 * @command php artisan test --compact tests/Feature/Views/FormMissingTextTest.php
 */
const FORM_MISSING_TEXT_HANDLE = 'form_missing_text';

$formMissingTextDir = '';

beforeEach(function () use (&$formMissingTextDir): void {
    $formMissingTextDir = storage_path('framework/testing/forms-'.ThrowawayRoot::segment().'-'.uniqid('', true));
    File::ensureDirectoryExists($formMissingTextDir);
    Config::set('statamic.forms.forms', $formMissingTextDir);

    $form = makeForm(FORM_MISSING_TEXT_HANDLE);
    $form->title('Missing Text');
    $form->save();
});

afterEach(function () use (&$formMissingTextDir): void {
    if ($formMissingTextDir !== '' && File::isDirectory($formMissingTextDir)) {
        File::deleteDirectory($formMissingTextDir);
    }
});

/**
 * Render one of the two form templates with its text switches on.
 *
 * @param  string  $view  The view name
 * @return string The rendered markup
 */
function renderFormMissingText(string $view): string
{
    return (string) Antlers::parse('{{ partial :src="view" }}', [
        'view' => $view,
        'form' => ['handle' => FORM_MISSING_TEXT_HANDLE],
        'heading_query' => true,
        'description_query' => true,
        'block_heading' => 'Screener',
        'block_description_query' => true,
        'background_color' => 'bg-auto',
    ], true);
}

it('prints no placeholder and no empty element for a form with neither property', function (string $view): void {
    $html = renderFormMissingText($view);

    expect($html)->toContain('<form')
        // The templates join the last two words with `&nbsp;`, so only the first are matched
        ->not->toContain('No heading')
        ->not->toContain('No description')
        ->not->toMatch('/<(p|h2)\b[^>]*>\s*<\/\1>/');
})->with([
    'form set' => ['sets/_form'],
    'form block' => ['page_builder/_uamsweb_block_form'],
]);

it('prints the description the form has', function (string $view) use (&$formMissingTextDir): void {
    File::append($formMissingTextDir.'/'.FORM_MISSING_TEXT_HANDLE.'.yaml', "description: 'Tell us how you feel'\n");

    expect(renderFormMissingText($view))->toContain('Tell us how you');
})->with([
    'form set' => ['sets/_form'],
    'form block' => ['page_builder/_uamsweb_block_form'],
]);
