<?php

declare(strict_types=1);

use Illuminate\Support\Collection as IlluminateCollection;
use Statamic\Auth\File\User as StatamicUser;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Globals\GlobalSet as StatamicGlobalSet;
use Statamic\Globals\Variables;
use Tests\TestCase;
use UAMSWeb\Aether\Redirects\Support\TaggedUrlLookup;

/**
 * UAMS-Web/aether-submodule-content#96: the lookup list and option collections
 * and the `tagged_url_parameters` global set that the tagged URL builder in
 * `uams-web/aether-redirects` reads.
 *
 * The collections and the global set are defined in `content/`. The two collection
 * blueprints are served by the add-on from its `collections.<handle>` blueprint
 * namespace (UAMS-Web/aether-redirects#237), so this host keeps no copy of them
 * (#1932). The cases below compare their fields with the add-on's own handles, so
 * a copy left in `resources/blueprints/collections/` would show here as a second
 * blueprint or a missing field.
 *
 * @command  php artisan test --compact tests/Feature/Redirects/LookupCollectionsTest.php
 */
uses(TestCase::class);

/**
 * A lookup collection, failing the test when it is not defined.
 */
function lookupCollection(string $handle): StatamicCollection
{
    return mustBe(StatamicCollection::class, Collection::findByHandle($handle), "the {$handle} collection");
}

/**
 * A lookup collection's only entry blueprint, failing the test when it has none
 * or more than one.
 */
function lookupBlueprint(string $handle): Blueprint
{
    expect(BlueprintFacade::in('collections/'.$handle))->toHaveCount(1);

    return mustBe(Blueprint::class, lookupCollection($handle)->entryBlueprint(), "the {$handle} entry blueprint");
}

/**
 * The field handles of a blueprint, in order.
 *
 * @return list<string>
 */
function lookupFieldHandles(Blueprint $blueprint): array
{
    $fields = mustBe(IlluminateCollection::class, $blueprint->fields()->all(), 'the blueprint fields');

    return array_values(array_map(strval(...), $fields->keys()->all()));
}

/**
 * The handles of the sites a collection or global set is on.
 *
 * @return list<string>
 */
function lookupSiteHandles(mixed $sites): array
{
    $handles = [];

    foreach (mustBe(IlluminateCollection::class, $sites, 'the sites')->all() as $handle) {
        $handles[] = mustBeString($handle, 'a site handle');
    }

    return $handles;
}

/**
 * An unsaved user holding one role. It needs an id, because Statamic caches each
 * user's permissions by id.
 */
function lookupUserWithRole(string $email, string $role): StatamicUser
{
    $user = mustBe(StatamicUser::class, User::make(), 'a new user');
    $user->id('lookup-collections-'.$role);
    $user->email($email);
    $user->assignRole($role);

    return $user;
}

it('defines both lookup collections on the default site only, with no route', function (string $handle): void {
    $collection = lookupCollection($handle);

    expect(lookupSiteHandles($collection->sites()))->toBe(['default'])
        ->and($collection->route('default'))->toBeNull();
})->coversNothing()->with([
    'lists' => [TaggedUrlLookup::LISTS_COLLECTION],
    'options' => [TaggedUrlLookup::OPTIONS_COLLECTION],
]);

it('gives a lookup list a title, its ordered member lists and the values it excludes', function (): void {
    // Statamic adds `slug` to every collection entry blueprint that does not declare it.
    expect(lookupFieldHandles(lookupBlueprint(TaggedUrlLookup::LISTS_COLLECTION)))->toBe(['title', 'members', 'excluded_values', 'slug']);
})->coversNothing();

it('gives a lookup option its list, a downstream list for each cascade step, and the active flag and order', function (): void {
    expect(lookupFieldHandles(lookupBlueprint(TaggedUrlLookup::OPTIONS_COLLECTION)))
        ->toBe(['title', 'value', 'list', ...TaggedUrlLookup::steps(), 'active', 'order', 'slug']);
})->coversNothing();

it('points every list field at the lookup lists collection', function (string $collection, string $field): void {
    $definition = mustBe(Field::class, lookupBlueprint($collection)->field($field), "the {$collection} {$field} field");

    expect($definition->get('collections'))->toBe([TaggedUrlLookup::LISTS_COLLECTION]);
})->coversNothing()->with(function (): array {
    $cases = [
        'list members' => [TaggedUrlLookup::LISTS_COLLECTION, 'members'],
        'option list' => [TaggedUrlLookup::OPTIONS_COLLECTION, 'list'],
    ];

    foreach (TaggedUrlLookup::steps() as $step) {
        $cases['option '.$step] = [TaggedUrlLookup::OPTIONS_COLLECTION, $step];
    }

    return $cases;
});

it('defines the tagged URL parameters global on the default site, with a generic list field for each step', function (): void {
    $global = mustBe(StatamicGlobalSet::class, GlobalSet::findByHandle(TaggedUrlLookup::PARAMETERS_GLOBAL), 'the tagged_url_parameters global set');
    $variables = mustBe(Variables::class, $global->in('default'), 'the default localization');
    $handles = lookupFieldHandles(mustBe(Blueprint::class, $variables->blueprint(), 'the global blueprint'));

    expect(lookupSiteHandles($global->sites()))->toBe(['default'])
        ->and($handles)->toContain(...array_map(static fn (string $step): string => 'fallback_'.$step, TaggedUrlLookup::steps()));
})->coversNothing();

it('lets the list manager role edit both collections and the global, and the editor role not', function (string $permission): void {
    expect(Role::find('list_manager'))->not->toBeNull()
        ->and(lookupUserWithRole('kirk@enterprise.test', 'list_manager')->hasPermission($permission))->toBeTrue()
        ->and(lookupUserWithRole('mccoy@enterprise.test', 'editor')->hasPermission($permission))->toBeFalse();
})->coversNothing()->with([
    'view lists' => ['view lookup_lists entries'],
    'edit lists' => ['edit lookup_lists entries'],
    'create lists' => ['create lookup_lists entries'],
    'delete lists' => ['delete lookup_lists entries'],
    'publish lists' => ['publish lookup_lists entries'],
    'view options' => ['view lookup_options entries'],
    'edit options' => ['edit lookup_options entries'],
    'create options' => ['create lookup_options entries'],
    'delete options' => ['delete lookup_options entries'],
    'publish options' => ['publish lookup_options entries'],
    'edit the global' => ['edit tagged_url_parameters globals'],
]);
