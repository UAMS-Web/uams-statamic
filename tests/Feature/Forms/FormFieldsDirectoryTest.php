<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Form as FormFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\BlueprintRepository;
use Statamic\Forms\Form;
use Tests\Support\FormsSubmodule;
use Tests\TestCase;

/**
 * Proves the fields of a form are read from the form definitions submodule, beside the form's
 * settings, and every other blueprint from `resources/blueprints` (#2890).
 *
 * The subject is the `blueprints_path` setting, which has no class to cover, so each test
 * declares `coversNothing()`. Saving from the Control Panel is
 * `tests/Feature/CP/Forms/FormFieldsControlPanelTest.php`.
 *
 * @command  php artisan test --compact tests/Feature/Forms/FormFieldsDirectoryTest.php
 */
uses(TestCase::class);

/**
 * The file a blueprint is read from, relative to the project root, with forward slashes.
 *
 * @param  string  $handle  A blueprint's full handle, such as `forms.contact`.
 */
function formFieldsBlueprintFile(string $handle): string
{
    $path = mustBeString(app(BlueprintRepository::class)->findStandardBlueprintPath($handle), 'blueprint path');

    return str_replace(str_replace('\\', '/', base_path()).'/', '', str_replace('\\', '/', $path));
}

it('reads only form blueprints from the form definitions', function (string $handle, string $file): void {
    expect(formFieldsBlueprintFile($handle))->toBe($file);
})->with([
    'a form' => ['forms.contact', 'resources/forms/blueprints/contact.yaml'],
    'a collection' => ['collections.posts.post', 'resources/blueprints/collections/posts/post.yaml'],
    'a global set' => ['globals.seo', 'resources/blueprints/globals/seo.yaml'],
    'an asset container' => ['assets.images', 'resources/blueprints/assets/images.yaml'],
    'a blueprint with no namespace' => ['user', 'resources/blueprints/user.yaml'],
])->coversNothing();

it('keeps no form fields in the public repository', function (): void {
    expect(glob(resource_path('blueprints/forms/*.yaml')))->toBe([]);
})->coversNothing();

it('finds the fields of every stored form', function (): void {
    FormsSubmodule::skipUnlessInitialized();

    $forms = FormFacade::all();

    // Guard against a vacuous pass over no forms
    expect($forms->count())->toBeGreaterThan(0);

    foreach ($forms as $form) {
        $form = mustBe(Form::class, $form, 'stored form');
        $handle = mustBeString($form->handle(), 'form handle');
        $blueprint = mustBe(Blueprint::class, BlueprintFacade::find('forms.'.$handle), "the fields of {$handle}");

        expect($blueprint->fields()->all()->isNotEmpty())->toBeTrue("[{$handle}] has no fields.");
    }
})->coversNothing();

it('lists no field file as a form', function (): void {
    FormsSubmodule::skipUnlessInitialized();

    // A form is a file at the top of the submodule, and nothing below it
    $settings = collect(File::files(resource_path('forms')))
        ->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'yaml')
        ->map(fn (SplFileInfo $file): string => $file->getBasename('.yaml'))
        ->sort()->values()->all();

    $listed = FormFacade::all()
        ->map(fn (mixed $form): string => mustBeString(mustBe(Form::class, $form, 'listed form')->handle(), 'form handle'))
        ->sort()->values()->all();

    expect(glob(resource_path('forms/blueprints/*.yaml')))->not->toBeEmpty()
        ->and($listed)->toBe($settings);
})->coversNothing();
