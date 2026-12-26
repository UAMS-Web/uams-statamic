<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Stache;
use Statamic\Facades\User;
use Statamic\Stache\Stores\CollectionsStore;
use Tests\Support\ContentSubmodule;
use Tests\Support\StacheIsolatedTestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\withoutMiddleware;

uses(StacheIsolatedTestCase::class);

/**
 * Condition and treatment entries open and save in the Control Panel (#2225).
 *
 * Neither collection has a route or a front-end profile, so their collection files
 * name no template and no preview target. Each test reads a collection file from
 * the `content` checkout into an isolated Stache, so the entry it saves is written
 * nowhere shared, and drives the edit and update endpoints the way the edit form
 * does. Every other collection file is loaded the same way, because the edit form
 * preloads the collections its entries fields name.
 *
 * The acting user is never saved, so nothing is written to the `users` submodule.
 *
 * @command  php artisan test --compact tests/Feature/CP/Collections/ClinicalConditionAndServiceEditFormTest.php
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);

    // The edit form preloads the collections its entries fields name and queries providers and locations
    foreach (glob(ContentSubmodule::collectionsPath().'/*.yaml') ?: [] as $path) {
        clinicalEditFormCollection(basename($path, '.yaml'));
    }

    // The page builder's sets name asset containers, and the edit form preloads each set
    Storage::fake('clinical-edit-form-probe');

    foreach (['audio', 'captions', 'files', 'images', 'logos', 'portraits', 'portraits_wide'] as $handle) {
        $container = mustBe(Statamic\Assets\AssetContainer::class, AssetContainer::make($handle), 'the probe asset container');
        $container->disk('clinical-edit-form-probe');
        $container->save();
    }
});

/**
 * Load a collection from its file in the `content` checkout into the isolated Stache.
 */
function clinicalEditFormCollection(string $handle): StatamicCollection
{
    $path = ContentSubmodule::collectionsPath().'/'.$handle.'.yaml';

    if (! is_file($path)) {
        ContentSubmodule::reportMissing('the '.$handle.' collection file');
    }

    $store = mustBe(CollectionsStore::class, Stache::store('collections'), 'the collections store');
    $collection = mustBe(StatamicCollection::class, $store->makeItemFromFile($path, mustBeString(file_get_contents($path), 'the collection file')), 'the collection');
    $collection->save();

    return $collection;
}

/**
 * An unsaved super user.
 */
function clinicalEditFormUser(): FileStatamicUser
{
    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('clinical-edit-form-user');
    $user->email('clinical-edit-form@example.test');
    $user->makeSuper();

    return $user;
}

/**
 * One block, because `aether-clinical` v0.18.0 imports the required `page_builder` field
 * into both blueprints (UAMS-Web/aether-clinical#279), so an entry with no block does not
 * save. The table of contents block is used because each of its required subfields has a
 * plain default.
 *
 * @return list<array<string, mixed>>
 */
function clinicalEditFormPageBuilder(): array
{
    return [[
        'id' => 'clinical-edit-form-block',
        'type' => 'uamsweb_block_table_of_contents',
        'enabled' => true,
        'block_heading' => 'On this page',
        'hide_block_heading' => false,
        'background_color' => 'bg-auto',
    ]];
}

dataset('clinical collections', [
    'conditions' => ['clinical_conditions', 'clinical_condition', [
        'schema_type' => ['selections' => ['MedicalCondition'], 'chain_complete' => true],
        'page_builder' => clinicalEditFormPageBuilder(),
    ], ['schema_infectious_agent', 'schema_infectious_agent_class']],
    'treatments' => ['clinical_services', 'clinical_service', [
        'schema_type' => ['selections' => ['MedicalTest'], 'chain_complete' => true],
        'schema_relevant_specialty' => ['Cardiovascular'],
        'schema_medicine_system' => ['WesternConventional'],
        'page_builder' => clinicalEditFormPageBuilder(),
    ], ['schema_imaging_technique', 'schema_procedure_type', 'schema_drug_query']],
]);

it('reads a collection with no route, template or preview target of its own', function (string $handle): void {
    $collection = clinicalEditFormCollection($handle);
    $file = mustBeArray($collection->fileData(), 'the collection file data');

    expect(mustBe(Collection::class, $collection->routes(), 'the collection routes')->filter()->all())->toBe([])
        ->and($file)->not->toHaveKey('template')
        ->and($file)->not->toHaveKey('preview_targets');
})->with('clinical collections')->coversNothing();

/**
 * @param  array<string, mixed>  $required  Values the blueprint requires before the entry saves
 * @param  list<string>  $hidden  Fields whose conditions hide them for that type, which the form leaves out
 */
it('opens and saves an entry through the Control Panel', function (string $handle, string $blueprint, array $required, array $hidden): void {
    $collection = clinicalEditFormCollection($handle);
    $site = mustBeString(mustBe(Collection::class, $collection->sites(), 'the collection sites')->first(), 'the collection site');

    $entry = mustBe(Entry::class, EntryFacade::make(), 'the probe entry');
    $entry->collection($handle);
    $entry->locale($site);
    $entry->id('clinical-edit-form-'.$handle);
    $entry->slug('clinical-edit-form-'.$handle);
    $entry->blueprint($blueprint);
    $entry->data(array_merge(['title' => 'Kirk'], $required));
    $entry->published(true);
    $entry->save();

    actingAs(clinicalEditFormUser());

    $edit = getJson(mustBeString(cp_route('collections.entries.edit', [$handle, $entry->id()]), 'the edit route'));
    $edit->assertOk();

    $values = array_merge(mustBeArray($edit->json('values'), 'the edit form values'), ['title' => 'Spock']);

    foreach ($hidden as $field) {
        unset($values[mustBeString($field, 'a hidden field')]);
    }

    patchJson(
        mustBeString(cp_route('collections.entries.update', [$handle, $entry->id()]), 'the update route'),
        array_merge($values, ['_blueprint' => $blueprint, '_localized' => []]),
    )->assertOk();

    $saved = mustBe(Entry::class, EntryFacade::find($entry->id()), 'the saved entry');

    expect($saved->get('title'))->toBe('Spock');
})->with('clinical collections')->coversNothing();
