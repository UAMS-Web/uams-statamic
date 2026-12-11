<?php

declare(strict_types=1);

use App\Providers\ListingsManagementServiceProvider;
use App\Support\ListingsManagement\OrganizationEntryScope;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Statamic\Auth\File\Role as FileRole;
use Statamic\Auth\File\User as FileUser;
use Statamic\Auth\UserGroup as FileUserGroup;
use Statamic\Contracts\Auth\RoleRepository;
use Statamic\Contracts\Auth\UserGroupRepository;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Facades\UserGroup;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\Tree;
use Tests\Support\StacheIsolatedTestCase;
use Tests\Support\ThrowawayRoot;
use UAMSWeb\Aether\People\EditingScope\EditingScopeRegistry;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\Access\ReviewQuery;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

uses(StacheIsolatedTestCase::class);

covers(OrganizationEntryScope::class, ListingsManagementServiceProvider::class);

/**
 * Google review access follows the organizations of a user's groups (#1936), tested with
 * the installed add-ons and their own blueprints: which reviews the add-on's list and
 * counts start from, and what its policy refuses.
 *
 * The organizations: a brand holding two clinics, cardiology (with a heart-failure
 * program below it) and dermatology.
 *
 * @command  vendor/bin/pest tests/Feature/Support/ListingsManagement/OrganizationEntryScopeTest.php
 */

/**
 * Save an entry without firing the site's save listeners.
 *
 * @param  array<string, mixed>  $data
 */
function listingsScopeEntry(string $collection, string $blueprint, string $id, array $data = []): void
{
    $entry = Entry::make();
    if (! $entry instanceof EntryItem) {
        throw new RuntimeException('Entry::make() did not make an entry');
    }

    $entry->collection($collection);
    $entry->blueprint($blueprint);
    $entry->locale('default');
    $entry->id($id);
    $entry->slug($id);
    $entry->data(['title' => $id, ...$data]);
    $entry->saveQuietly();
}

/**
 * Change one field of a saved entry.
 */
function listingsScopeSet(string $id, string $field, mixed $value): void
{
    $entry = Entry::find($id);
    if (! $entry instanceof EntryItem) {
        throw new RuntimeException('No entry '.$id);
    }

    $entry->set($field, $value);
    $entry->saveQuietly();
}

/**
 * Save a user group covering one organization.
 */
function listingsScopeGroup(string $handle, string $organization): void
{
    $group = UserGroup::make();
    if (! $group instanceof FileUserGroup) {
        throw new RuntimeException('UserGroup::make() did not make a group');
    }

    $group->handle($handle);
    $group->title($handle);
    $group->data(['organizations' => [$organization]]);
    $group->save();
}

/**
 * Save a role.
 *
 * @param  list<string>  $permissions
 */
function listingsScopeRole(string $handle, array $permissions): void
{
    $role = Role::make($handle);
    if (! $role instanceof FileRole) {
        throw new RuntimeException('Role::make() did not make a role');
    }

    $role->title($handle);
    $role->permissions($permissions);
    $role->save();
}

/**
 * A user in the given groups, holding `view reviews` unless told otherwise.
 *
 * @param  list<string>  $groups
 * @param  list<string>  $roles
 * @param  string  $id  A user's permissions are cached by id, so one with other roles needs its own.
 */
function listingsScopeUser(array $groups, array $roles = ['reviewer'], string $id = 'review-reader'): FileUser
{
    $user = User::make();
    if (! $user instanceof FileUser) {
        throw new RuntimeException('User::make() did not make a file user');
    }

    $user->id($id);
    $user->email($id.'@example.test');

    foreach ($groups as $group) {
        $user->addToGroup($group);
    }

    foreach ($roles as $role) {
        $user->assignRole($role);
    }

    $user->saveQuietly();

    return $user;
}

/**
 * Store one review and return it.
 */
function listingsScopeReview(string $id, ?string $location, ?string $provider = null): StoredReview
{
    $review = new StoredReview(
        location: 'locations/'.$id,
        reviewId: $id,
        rating: 4,
        createdAt: new DateTimeImmutable('now'),
        updatedAt: new DateTimeImmutable('now'),
        comment: 'A review',
        locationEntryId: $location,
        providerEntryId: $provider,
    );

    app(ReviewStore::class)->save($review, new DateTimeImmutable('now'));

    return $review;
}

/**
 * The ids of the reviews the add-on's list shows a user, sorted. The count is asked for
 * separately and has to agree.
 *
 * @return list<string>
 */
function listingsScopeVisible(FileUser $user): array
{
    $query = app(ReviewQuery::class);
    $ids = [];

    foreach ($query->visibleTo($user)->get() as $row) {
        $id = $row->getAttribute('review_id');
        $ids[] = \is_string($id) ? $id : '';
    }

    sort($ids);

    expect($query->visibleTo($user)->count())->toBe(\count($ids));

    return $ids;
}

/**
 * Stand in for the registration `aether-clinical` adds in UAMS-Web/aether-clinical#126.
 */
function listingsScopeRegisterLocations(): void
{
    app(EditingScopeRegistry::class)->register('clinical_locations');
}

beforeEach(function (): void {
    // Groups and roles are files of their own, outside the isolated Stache
    $this->accounts = storage_path('framework/testing/listings-scope/'.ThrowawayRoot::segment());
    File::ensureDirectoryExists($this->accounts);
    app(UserGroupRepository::class)->path($this->accounts.'/groups.yaml');
    app(RoleRepository::class)->path($this->accounts.'/roles.yaml');

    // Reviews are off in the site's config, and the add-on reads the switch as it boots
    Config::set('aether-listings-management.reviews.enabled', true);
    $provider = app()->getProvider(ServiceProvider::class);
    if (! $provider instanceof ServiceProvider) {
        throw new RuntimeException('aether-listings-management is not installed');
    }

    $provider->bootAddon();

    $migrations = \dirname((string) (new ReflectionClass(ServiceProvider::class))->getFileName(), 2).'/database/migrations';
    Artisan::call('migrate', ['--path' => [$migrations.'/shared', $migrations.'/reviews'], '--realpath' => true, '--force' => true]);

    foreach (['organizations', 'people', 'clinical_locations', 'clinical_expertise'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->title($handle);
        $collection->sites(['default']);

        if ($handle === 'organizations') {
            $collection->structureContents(['root' => false]);
        }

        $collection->saveQuietly();
    }

    foreach (['brand', 'cardiology', 'heart-failure', 'dermatology'] as $id) {
        listingsScopeEntry('organizations', 'organization', $id);
    }

    $structure = CollectionFacade::findByHandle('organizations')?->structure();
    $tree = $structure instanceof CollectionStructure ? $structure->in('default') ?? $structure->makeTree('default') : null;
    if (! $tree instanceof Tree) {
        throw new RuntimeException('The organizations collection has no tree');
    }

    $tree->tree([['entry' => 'brand', 'children' => [
        ['entry' => 'cardiology', 'children' => [['entry' => 'heart-failure']]],
        ['entry' => 'dermatology'],
    ]]]);
    $tree->saveQuietly();

    listingsScopeGroup('cardiology_staff', 'cardiology');
    listingsScopeGroup('dermatology_staff', 'dermatology');
    listingsScopeGroup('brand_staff', 'brand');

    listingsScopeRole('reviewer', ['view reviews']);
    listingsScopeRole('replier', ['view reviews', 'create review replies']);
    listingsScopeRole('administrator', ['view reviews', 'configure collections']);

    listingsScopeEntry('clinical_locations', 'location', 'heart-clinic', ['brand_organization' => ['heart-failure']]);
    listingsScopeEntry('clinical_locations', 'location', 'skin-clinic', ['brand_organization' => ['dermatology']]);
    listingsScopeEntry('clinical_locations', 'location', 'loose-clinic');
    listingsScopeEntry('people', 'person', 'heart-doctor', ['resident_academic_department' => ['cardiology']]);
    listingsScopeEntry('people', 'person', 'skin-doctor', ['resident_academic_department' => ['dermatology']]);
    listingsScopeEntry('clinical_expertise', 'clinical_expertise', 'heart-expertise', ['brand_organizations' => ['cardiology']]);
});

afterEach(function (): void {
    File::deleteDirectory($this->accounts);
});

it('binds the organization rules to the add-on contract, with scoping left on', function (): void {
    expect(app(EntryScope::class)::class)->toBe(OrganizationEntryScope::class)
        ->and(config('aether-listings-management.access.unscoped'))->toBeFalse();
});

it('shows a location review to its own clinic and hides another clinic\'s', function (): void {
    listingsScopeRegisterLocations();
    $mine = listingsScopeReview('mine', 'heart-clinic');
    $theirs = listingsScopeReview('theirs', 'skin-clinic');
    $user = listingsScopeUser(['cardiology_staff']);

    expect(listingsScopeVisible($user))->toBe(['mine'])
        ->and(Gate::forUser($user)->allows('view', $mine))->toBeTrue()
        ->and(Gate::forUser($user)->allows('view', $theirs))->toBeFalse();
});

it('shows a provider review when either the provider or the location is in scope', function (): void {
    listingsScopeRegisterLocations();
    listingsScopeReview('both', 'heart-clinic', 'heart-doctor');
    listingsScopeReview('by-location', 'heart-clinic', 'skin-doctor');
    $byProvider = listingsScopeReview('by-provider', 'skin-clinic', 'heart-doctor');
    $neither = listingsScopeReview('neither', 'skin-clinic', 'skin-doctor');
    $user = listingsScopeUser(['cardiology_staff']);

    expect(listingsScopeVisible($user))->toBe(['both', 'by-location', 'by-provider'])
        ->and(Gate::forUser($user)->allows('view', $byProvider))->toBeTrue()
        ->and(Gate::forUser($user)->allows('view', $neither))->toBeFalse();
});

it('adds the scopes of every group a user is in, and the actions of every role', function (): void {
    listingsScopeRegisterLocations();
    listingsScopeReview('heart', 'heart-clinic');
    $skin = listingsScopeReview('skin', 'skin-clinic');
    $user = listingsScopeUser(['cardiology_staff', 'dermatology_staff'], ['reviewer', 'replier']);

    expect(listingsScopeVisible($user))->toBe(['heart', 'skin'])
        ->and(Gate::forUser($user)->allows('draftReply', $skin))->toBeTrue()
        ->and(Gate::forUser($user)->allows('sendReply', $skin))->toBeFalse();
});

it('follows an entry moved to another organization', function (): void {
    listingsScopeRegisterLocations();
    $review = listingsScopeReview('moved', 'heart-clinic');
    $user = listingsScopeUser(['cardiology_staff']);

    expect(listingsScopeVisible($user))->toBe(['moved']);

    listingsScopeSet('heart-clinic', 'brand_organization', ['dermatology']);

    expect(listingsScopeVisible($user))->toBe([])
        ->and(Gate::forUser($user)->allows('view', $review))->toBeFalse();
});

it('follows a change of group membership', function (): void {
    listingsScopeRegisterLocations();
    listingsScopeReview('heart', 'heart-clinic');
    $skin = listingsScopeReview('skin', 'skin-clinic');

    expect(listingsScopeVisible(listingsScopeUser(['cardiology_staff'])))->toBe(['heart']);

    $moved = listingsScopeUser(['dermatology_staff']);

    expect(listingsScopeVisible($moved))->toBe(['skin'])
        ->and(Gate::forUser($moved)->allows('view', $skin))->toBeTrue();
});

it('leaves a listing with no organization, or no entry, to unlimited users', function (): void {
    listingsScopeRegisterLocations();
    $loose = listingsScopeReview('loose', 'loose-clinic');
    $unlinked = listingsScopeReview('unlinked', null);
    $limited = listingsScopeUser(['cardiology_staff']);

    expect(listingsScopeVisible($limited))->toBe([])
        ->and(Gate::forUser($limited)->allows('view', $loose))->toBeFalse()
        ->and(Gate::forUser($limited)->allows('view', $unlinked))->toBeFalse();

    $administrator = listingsScopeUser([], ['administrator'], 'administrator');

    expect(listingsScopeVisible($administrator))->toBe(['loose', 'unlinked'])
        ->and(Gate::forUser($administrator)->allows('view', $loose))->toBeTrue()
        ->and(app(EntryScope::class)->entryIds($administrator))->toBeNull()
        ->and(app(EntryScope::class)->allows($administrator, 'no-such-entry'))->toBeTrue();
});

it('gives nothing through a top-level organization or no group', function (?string $group): void {
    listingsScopeRegisterLocations();
    $review = listingsScopeReview('heart', 'heart-clinic', 'heart-doctor');
    $user = listingsScopeUser($group === null ? [] : [$group]);

    expect(listingsScopeVisible($user))->toBe([])
        ->and(Gate::forUser($user)->allows('view', $review))->toBeFalse();
})->with([
    'the top-level organization' => ['brand_staff'],
    'no group' => [null],
]);

it('gives nothing to organization membership without review permission', function (): void {
    listingsScopeRegisterLocations();
    $review = listingsScopeReview('heart', 'heart-clinic');
    $user = listingsScopeUser(['cardiology_staff'], []);

    expect(listingsScopeVisible($user))->toBe([])
        ->and(Gate::forUser($user)->allows('viewAny', StoredReview::class))->toBeFalse()
        ->and(Gate::forUser($user)->allows('view', $review))->toBeFalse();
});

it('shows nothing and says why when no scope is bound', function (): void {
    listingsScopeRegisterLocations();
    listingsScopeReview('heart', 'heart-clinic');
    $user = listingsScopeUser(['cardiology_staff']);

    expect(Gate::forUser($user)->inspect('viewAny', StoredReview::class)->allowed())->toBeTrue();

    app()->offsetUnset(EntryScope::class);

    $response = Gate::forUser($user)->inspect('viewAny', StoredReview::class);

    expect(listingsScopeVisible($user))->toBe([])
        ->and($response->allowed())->toBeFalse()
        ->and($response->message())->toBe(Access::UNCONFIGURED);
});

it('hides reviews tied only to a collection that is not registered yet', function (): void {
    // The registry this site builds, less any registration of the locations
    $registry = new EditingScopeRegistry;
    $registry->register('people');
    app()->instance(EditingScopeRegistry::class, $registry);

    $location = listingsScopeReview('location', 'heart-clinic');
    $provider = listingsScopeReview('provider', 'heart-clinic', 'heart-doctor');
    $user = listingsScopeUser(['cardiology_staff']);

    expect(listingsScopeVisible($user))->toBe(['provider'])
        ->and(Gate::forUser($user)->allows('view', $location))->toBeFalse()
        ->and(Gate::forUser($user)->allows('view', $provider))->toBeTrue();
});

it('names the same entries whichever way it is asked', function (): void {
    listingsScopeRegisterLocations();
    // Registered, and in the organization, but never an entry a listing belongs to
    app(EditingScopeRegistry::class)->register('clinical_expertise');
    $user = listingsScopeUser(['cardiology_staff']);
    $scope = app(EntryScope::class);

    $listed = $scope->entryIds($user) ?? [];
    sort($listed);

    $every = ['heart-clinic', 'heart-doctor', 'heart-expertise', 'loose-clinic', 'no-such-entry', 'skin-clinic', 'skin-doctor'];

    expect($listed)->toBe(['heart-clinic', 'heart-doctor'])
        ->and(array_values(array_filter($every, static fn (string $id): bool => $scope->allows($user, $id))))->toBe($listed);
});
