<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Gate;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint as FieldsBlueprint;
use Statamic\Fields\Field;
use Statamic\Taxonomies\Taxonomy as StatamicTaxonomy;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaBlueprintDefaultsController;
use UAMSWeb\Aether\Schema\Templates\SchemaSectionDefaultsRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaSiteDefaultsRepository;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

uses(StacheIsolatedTestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaBlueprintDefaultsController::class);

/**
 * `SchemaBlueprintDefaultsController` lists the collections and taxonomies whose blueprints
 * can hold Schema Templates defaults, and shows and saves one blueprint's defaults
 * (UAMS-Web/uams-statamic#848).
 *
 * The site and section defaults are stubbed, so the real `resources/addons` file is never
 * read. The acting user is never saved, so nothing is written to the `users` submodule.
 *
 * The inherit fields are never read-only, and they default to "Inherit" whatever the site and
 * the section say (UAMS-Web/uams-statamic#1549, built in #1555): the blueprint's own
 * `enabled`, on this form and never locked, can turn output on, and then the cascade reads them.
 *
 * Mutation: no survivor on UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaBlueprintDefaultsController,
 * without --covered-only.
 *
 * @command  php artisan test --compact tests/Feature/Http/Controllers/CP/SchemaTemplates/SchemaBlueprintDefaultsControllerTest.php
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);
    withoutVite();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('blueprint-defaults-user');
    $user->email('blueprint-defaults@example.test');
    $user->makeSuper();

    actingAs($user);

    // The entry pickers on the form list this collection
    Collection::make('schema_objects')->save();

    blueprintDefaultsStub();
});

/**
 * Stub the site's and the section's defaults, expecting the site handle they are read for.
 *
 * @param  array<mixed>  $site
 * @param  array<mixed>  $section
 */
function blueprintDefaultsStub(array $site = [], array $section = [], string $siteHandle = 'default'): void
{
    app()->instance(SchemaSiteDefaultsRepository::class, Mockery::mock(
        SchemaSiteDefaultsRepository::class,
        fn (MockInterface $mock) => $mock->allows('get')->with($siteHandle)->andReturns($site)
    ));
    app()->instance(SchemaSectionDefaultsRepository::class, Mockery::mock(
        SchemaSectionDefaultsRepository::class,
        fn (MockInterface $mock) => $mock->allows('get')->andReturnUsing(
            fn (string $handle, string $type): array => str_starts_with($handle, 'probe_') && in_array($type, ['collection', 'taxonomy'], true) ? $section : []
        )
    ));
}

/**
 * Save a collection or taxonomy with a title.
 */
function blueprintDefaultsSection(string $type, string $handle, mixed $title): void
{
    $section = $type === 'taxonomy'
        ? mustBe(StatamicTaxonomy::class, Taxonomy::make($handle), 'the taxonomy')
        : mustBe(StatamicCollection::class, Collection::make($handle), 'the collection');
    $section->title($title);
    $section->save();
}

/**
 * Save a blueprint for a section.
 */
function blueprintDefaultsBlueprint(string $namespace, string $handle, mixed $title): void
{
    $blueprint = mustBe(FieldsBlueprint::class, Blueprint::make($handle), 'the blueprint');
    $blueprint->setNamespace($namespace);
    $blueprint->setContents(['title' => $title]);
    $blueprint->save();
}

/**
 * The URL of a blueprint defaults route.
 *
 * @param  array<int, string>  $parameters
 */
function blueprintDefaultsRoute(string $action, array $parameters = []): string
{
    return mustBeString(cp_route('schema-templates.blueprint-defaults.'.$action, $parameters), 'the route');
}

/**
 * The edit form for a section's blueprint, as the data behind the page.
 *
 * @return array<mixed>
 */
function blueprintDefaultsForm(string $type = 'collection', string $section = 'probe_posts', string $blueprint = 'article'): array
{
    $response = getJson(blueprintDefaultsRoute('edit', [$type, $section, $blueprint]));
    $response->assertOk();

    return mustBeArray($response->json(), 'the form');
}

/**
 * One setting of each field on the form, by field handle.
 *
 * @param  array<mixed>  $form
 * @return array<string, mixed>
 */
function blueprintDefaultsFieldSetting(array $form, string $setting): array
{
    $settings = [];
    foreach (mustBeArray(data_get($form, 'blueprint.tabs.0.sections.0.fields'), 'the fields') as $field) {
        $field = mustBeArray($field, 'a field');
        $settings[mustBeString($field['handle'] ?? null, 'the handle')] = $field[$setting] ?? null;
    }

    return $settings;
}

/**
 * Refuse one ability to a super user, who passes every other Control Panel gate.
 */
function blueprintDefaultsDeny(string $denied): void
{
    Gate::before(fn (mixed $user, string $ability): ?bool => $ability === $denied ? false : null);
}

it('shows the form for a collection\'s or a taxonomy\'s blueprint', function (string $type, string $namespace): void {
    blueprintDefaultsSection('collection', 'probe_posts', 'The collection');
    blueprintDefaultsSection('taxonomy', 'probe_posts', 'The taxonomy');
    blueprintDefaultsBlueprint('collections.probe_posts', 'article', 'The collections blueprint');
    blueprintDefaultsBlueprint('taxonomies.probe_posts', 'article', 'The taxonomies blueprint');

    $form = blueprintDefaultsForm($type);

    expect($form['title'] ?? null)->toBe(sprintf("The %s \u{203A} The %s blueprint: Schema Blueprint Defaults", $type, $namespace))
        ->and($form['icon'] ?? null)->toBe('blueprints')
        ->and($form['submitUrl'] ?? null)->toBe(blueprintDefaultsRoute('update', [$type, 'probe_posts', 'article']))
        ->and($form['submitMethod'] ?? null)->toBe('PATCH')
        ->and(array_keys(blueprintDefaultsFieldSetting($form, 'handle')))->toBe([
            'enabled', 'inherit_webpage_entry', 'webpage_entry', 'inherit_main_content_entry', 'main_content_entry',
        ]);
})->with([
    ['collection', 'collections'],
    ['taxonomy', 'taxonomies'],
]);

it('defaults to Inherit whatever the section\'s own form saves', function (string $type, string $enabled, bool $disabled): void {
    blueprintDefaultsStub(['enabled' => ! $disabled]);
    app()->forgetInstance(SchemaSectionDefaultsRepository::class);
    blueprintDefaultsSection($type, 'probe_posts', 'Probe posts');

    patchJson(mustBeString(cp_route('schema-templates.section-defaults.update', [$type, 'probe_posts']), 'the route'), ['enabled' => $enabled])
        ->assertOk();

    // The form stores a boolean, where the other setting is a string
    expect((new SchemaSectionDefaultsRepository)->get('probe_posts', $type)['enabled'] ?? null)->toBe(! $disabled);

    $form = blueprintDefaultsForm($type);
    $readOnly = blueprintDefaultsFieldSetting($form, 'read_only');

    expect($readOnly['inherit_webpage_entry'] ?? null)->toBeFalse()
        ->and($readOnly['inherit_main_content_entry'] ?? null)->toBeFalse()
        ->and(data_get($form, 'values.inherit_webpage_entry'))->toBe('true')
        ->and(data_get($form, 'values.inherit_main_content_entry'))->toBe('true');
})->with([
    'collection disabled' => ['collection', 'false', true],
    'collection enabled' => ['collection', 'true', false],
    'taxonomy disabled' => ['taxonomy', 'false', true],
    'taxonomy enabled' => ['taxonomy', 'true', false],
]);

it('defaults to Inherit whatever the selected site\'s defaults say', function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        '7' => ['name' => 'Seven', 'url' => '/seven/', 'locale' => 'en_US'],
    ]);
    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');

    // A handle that is digits is an integer by the time the site holds it
    Site::setSelected('7');
    blueprintDefaultsStub(['enabled' => 'false'], ['enabled' => 'inherit'], '7');

    expect(data_get(blueprintDefaultsForm(), 'values.inherit_webpage_entry'))->toBe('true');
});
