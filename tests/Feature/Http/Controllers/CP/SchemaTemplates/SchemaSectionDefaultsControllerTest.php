<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Facades\Collection;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\User;
use Statamic\Taxonomies\Taxonomy as StatamicTaxonomy;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaSectionDefaultsController;
use UAMSWeb\Aether\Schema\Templates\SchemaSectionDefaultsRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaSiteDefaultsRepository;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

uses(StacheIsolatedTestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaSectionDefaultsController::class);

/**
 * The Schema Section Defaults form never locks its inherit fields, and defaults them to "Inherit"
 * whatever the site says (UAMS-Web/uams-statamic#1549, built in #1555).
 *
 * Below a section is the blueprint, whose `enabled` field is never locked: it can turn output on
 * under a disabled site or section, and then the cascade reads the section's inherit fields
 * whenever the blueprint inherits.
 *
 * The controller also lists the collections and taxonomies whose defaults can be edited, and
 * saves a section's form (UAMS-Web/uams-statamic#849).
 *
 * The site defaults are stubbed, to show that no setting of them changes the form, so the real
 * `resources/addons` file is never read. The acting
 * user is never saved, so nothing is written to the `users` submodule.
 *
 * @command  php artisan test --compact tests/Feature/Http/Controllers/CP/SchemaTemplates/SchemaSectionDefaultsControllerTest.php
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);
    withoutVite();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('section-defaults-user');
    $user->email('section-defaults@example.test');
    $user->makeSuper();

    actingAs($user);

    // The entry pickers on the form list this collection
    Collection::make('schema_objects')->save();

    $section = mustBe(StatamicCollection::class, Collection::make('probe_posts'), 'the collection');
    $section->title('Probe posts');
    $section->save();
});

/**
 * Stub the site's defaults.
 *
 * @param  array<mixed>  $site
 */
function sectionDefaultsSite(array $site): void
{
    app()->instance(SchemaSiteDefaultsRepository::class, Mockery::mock(
        SchemaSiteDefaultsRepository::class,
        fn (MockInterface $mock) => $mock->allows('get')->with('default')->andReturns($site)
    ));
}

/**
 * The edit form for the probe collection's section defaults, as the data behind the page.
 *
 * @return array<mixed>
 */
function sectionDefaultsForm(string $type = 'collection', string $handle = 'probe_posts'): array
{
    $response = getJson(sectionDefaultsRoute('edit', [$type, $handle]));
    $response->assertOk();

    return mustBeArray($response->json(), 'the form');
}

/**
 * The URL of a section defaults route.
 *
 * @param  array<int, string>  $parameters
 */
function sectionDefaultsRoute(string $action, array $parameters = []): string
{
    return mustBeString(cp_route('schema-templates.section-defaults.'.$action, $parameters), 'the route');
}

/**
 * Save a collection or taxonomy with a title.
 */
function sectionDefaultsSection(string $type, string $handle, mixed $title): void
{
    $section = $type === 'taxonomy'
        ? mustBe(StatamicTaxonomy::class, Taxonomy::make($handle), 'the taxonomy')
        : mustBe(StatamicCollection::class, Collection::make($handle), 'the collection');
    $section->title($title);
    $section->save();
}

/**
 * Whether each inherit field is read-only, and the value each shows.
 *
 * @param  array<mixed>  $form
 * @return list<mixed>
 */
function sectionDefaultsInheritState(array $form): array
{
    $readOnly = [];
    foreach (mustBeArray(data_get($form, 'blueprint.tabs.0.sections.0.fields'), 'the fields') as $field) {
        $field = mustBeArray($field, 'a field');
        $readOnly[mustBeString($field['handle'] ?? null, 'the handle')] = $field['read_only'] ?? null;
    }

    return [
        $readOnly['inherit_webpage_entry'] ?? null,
        $readOnly['inherit_main_content_entry'] ?? null,
        data_get($form, 'values.inherit_webpage_entry'),
        data_get($form, 'values.inherit_main_content_entry'),
    ];
}

it('names a collection\'s or a taxonomy\'s form by its title', function (string $type): void {
    sectionDefaultsSection('taxonomy', 'probe_posts', 'The taxonomy');
    (new SchemaSectionDefaultsRepository)->put('probe_posts', 'taxonomy', ['enabled' => true]);

    $form = sectionDefaultsForm($type);

    expect($form['title'] ?? null)->toBe(($type === 'collection' ? 'Probe posts' : 'The taxonomy').': Schema Section Defaults')
        ->and($form['icon'] ?? null)->toBe('folder')
        ->and($form['submitUrl'] ?? null)->toBe(sectionDefaultsRoute('update', [$type, 'probe_posts']))
        ->and(data_get($form, 'values.enabled'))->toBe($type === 'collection' ? 'inherit' : 'true');
})->with(['collection', 'taxonomy']);
