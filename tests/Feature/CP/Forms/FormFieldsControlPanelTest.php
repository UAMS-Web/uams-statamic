<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\User;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\StacheIsolatedTestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

/**
 * Proves the Control Panel opens a form's fields from the directory beside the form's settings,
 * saves a change there, and saves a new form's fields there (#2890).
 *
 * The real directories are replaced by throwaway ones that keep the site's shape: the form
 * fields are in `blueprints/` inside the forms directory, and every other blueprint is
 * elsewhere. The subject is the `blueprints_path` setting, so each test declares
 * `coversNothing()`.
 *
 * @command  php artisan test --compact tests/Feature/CP/Forms/FormFieldsControlPanelTest.php
 */
uses(StacheIsolatedTestCase::class);

/**
 * Per-test forms directory, with the form fields in `blueprints/` inside it.
 *
 * @var string Filesystem path to the per-test forms directory.
 */
$formFieldsDir = '';

beforeEach(function () use (&$formFieldsDir): void {
    // Point form settings and form fields at a throwaway directory
    $formFieldsDir = storage_path('framework/testing/forms-'.uniqid('', true));
    File::ensureDirectoryExists($formFieldsDir);
    Config::set('statamic.forms.forms', $formFieldsDir);
    BlueprintFacade::setDirectories([
        'default' => $this->fakeBlueprintDirectory,
        'forms' => $formFieldsDir.'/blueprints',
    ]);

    // Post without a CSRF token and render without built assets
    withoutMiddleware(PreventRequestForgery::class);
    withoutVite();

    // Sign in as a super user, who holds every permission
    $user = mustBe(FileStatamicUser::class, User::make(), 'user');
    $user->id((string) Str::uuid());
    $user->email('form-fields-super@example.test');
    $user->makeSuper();
    $user->save();
    actingAs($user);
});

afterEach(function () use (&$formFieldsDir): void {
    if ($formFieldsDir !== '' && File::isDirectory($formFieldsDir)) {
        File::deleteDirectory($formFieldsDir);
    }
});

/**
 * Send the field editor's save for one text field.
 *
 * @param  string  $form  The form's handle.
 * @param  string  $display  The field's label.
 */
function saveFormFieldFromControlPanel(string $form, string $display): void
{
    patchJson(mustBeString(cp_route('blueprints.forms.update', $form), 'fields route'), [
        'tabs' => [[
            'handle' => 'main',
            'display' => 'Main',
            'sections' => [[
                'fields' => [[
                    'type' => 'inline',
                    'handle' => 'name',
                    'config' => ['type' => 'text', 'display' => $display],
                ]],
            ]],
        ]],
    ])->assertSuccessful();
}

it('opens the fields of a form and saves a change beside its settings', function () use (&$formFieldsDir): void {
    $form = makeForm('form_fields_probe');
    $form->title('Fields probe');
    $form->save();

    File::ensureDirectoryExists($formFieldsDir.'/blueprints');
    File::put($formFieldsDir.'/blueprints/form_fields_probe.yaml', Yaml::dump([
        'tabs' => ['main' => ['sections' => [['fields' => [
            ['handle' => 'name', 'field' => ['type' => 'text', 'display' => 'Stored label']],
        ]]]]],
    ], 10));

    // The editor shows the stored field
    get(mustBeString(cp_route('blueprints.forms.edit', 'form_fields_probe'), 'fields route'))
        ->assertOk()
        ->assertSee('Stored label');

    saveFormFieldFromControlPanel('form_fields_probe', 'Changed label');

    // The change is in the same file, and nothing was written to the other directory
    expect(File::get($formFieldsDir.'/blueprints/form_fields_probe.yaml'))->toContain('Changed label')
        ->and(File::exists($this->fakeBlueprintDirectory.'/forms'))->toBeFalse();
})->coversNothing();

it('saves the fields of a new form beside its settings', function () use (&$formFieldsDir): void {
    postJson(mustBeString(cp_route('forms.store'), 'store route'), [
        'title' => 'New fields probe',
        'handle' => 'new_fields_probe',
    ])->assertSuccessful();

    saveFormFieldFromControlPanel('new_fields_probe', 'Your name');

    expect(File::exists($formFieldsDir.'/new_fields_probe.yaml'))->toBeTrue()
        ->and(File::get($formFieldsDir.'/blueprints/new_fields_probe.yaml'))->toContain('Your name')
        ->and(File::exists($this->fakeBlueprintDirectory.'/forms'))->toBeFalse();
})->coversNothing();
