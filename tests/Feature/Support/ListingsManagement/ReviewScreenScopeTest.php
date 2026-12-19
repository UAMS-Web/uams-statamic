<?php

declare(strict_types=1);

use App\Providers\ListingsManagementServiceProvider;
use App\Support\ListingsManagement\OrganizationEntryScope;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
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
use Statamic\Statamic;
use Statamic\Structures\CollectionStructure;
use Statamic\Structures\Tree;
use Tests\Support\StacheIsolatedTestCase;
use Tests\Support\ThrowawayRoot;
use UAMSWeb\Aether\People\ListingsManagement\Access\Access;
use UAMSWeb\Aether\People\ListingsManagement\Access\EntryScope;
use UAMSWeb\Aether\People\ListingsManagement\ServiceProvider;
use UAMSWeb\Aether\People\ListingsManagement\Storage\ReviewStore;
use UAMSWeb\Aether\People\ListingsManagement\Storage\StoredReview;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

uses(StacheIsolatedTestCase::class);

covers(OrganizationEntryScope::class, ListingsManagementServiceProvider::class);

/**
 * The review Control Panel screen, read the way an employee reads it (#2091), with the
 * installed `aether-listings-management`, `aether-people` and `aether-clinical`.
 *
 * `OrganizationEntryScopeTest` asks the add-on's query and policy directly. These tests
 * go through the screen's routes instead, signed in as an ordinary employee, so a screen
 * that read around the scope would show it here.
 *
 * Reviews are off on the site and the add-on registers its review routes only while
 * booting with them on. Each test switches them on for itself, boots the add-on again,
 * and mounts the routes that boot added under the Control Panel's own middleware.
 *
 * The organizations: a brand holding two clinics, cardiology and dermatology. The heart
 * clinic belongs to cardiology and the skin clinic to dermatology.
 *
 * @command  vendor/bin/pest tests/Feature/Support/ListingsManagement/ReviewScreenScopeTest.php
 */

/**
 * Save an entry without firing the site's save listeners.
 *
 * @param  array<string, mixed>  $data
 */
function reviewScreenEntry(string $collection, string $blueprint, string $id, array $data = []): void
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
 * Save a user group covering one organization.
 */
function reviewScreenGroup(string $handle, string $organization): void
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
function reviewScreenRole(string $handle, array $permissions): void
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
 * An employee in the given groups, with the given roles. Never a super user.
 *
 * @param  list<string>  $groups
 * @param  list<string>  $roles
 * @param  string  $id  A user's permissions are cached by id, so each user needs its own.
 */
function reviewScreenUser(string $id, array $groups, array $roles): FileUser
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

    expect($user->isSuper())->toBeFalse();

    return $user;
}

/**
 * Store one review and return it.
 */
function reviewScreenReview(string $id, string $location): StoredReview
{
    $review = new StoredReview(
        location: 'locations/'.$id,
        reviewId: $id,
        rating: 4,
        createdAt: new DateTimeImmutable('now'),
        updatedAt: new DateTimeImmutable('now'),
        comment: 'A review of '.$location,
        locationEntryId: $location,
    );

    app(ReviewStore::class)->save($review, new DateTimeImmutable('now'));

    return $review;
}

/**
 * The URL of a review screen route.
 */
function reviewScreenUrl(string $name): string
{
    $url = cp_route('listings-management.'.$name);
    if (! is_string($url)) {
        throw new RuntimeException('No Control Panel route '.$name);
    }

    return $url;
}

/**
 * One field of each row or option a page prop holds, in order.
 *
 * @return list<string>
 */
function reviewScreenPluck(mixed $items, string $key): array
{
    // The page's props reach the assertion as collections
    if ($items instanceof Arrayable) {
        $items = $items->toArray();
    }

    if (! is_array($items)) {
        throw new RuntimeException('Expected a list, got '.get_debug_type($items));
    }

    $values = [];

    foreach ($items as $item) {
        $value = is_array($item) ? ($item[$key] ?? null) : null;
        if (! is_string($value)) {
            throw new RuntimeException('An item has no string '.$key);
        }

        $values[] = $value;
    }

    return $values;
}

/**
 * The same strings, sorted.
 *
 * @param  list<string>  $values
 * @return list<string>
 */
function reviewScreenSorted(array $values): array
{
    sort($values);

    return $values;
}

beforeEach(function (): void {
    // What the site boots with, before the tests switch reviews on
    $this->booted = [
        'reviews' => config('aether-listings-management.reviews.enabled'),
        'unscoped' => config('aether-listings-management.access.unscoped'),
        'scope' => app()->bound(EntryScope::class) ? app(EntryScope::class)::class : null,
    ];

    // Groups and roles are files of their own, outside the isolated Stache
    $this->accounts = storage_path('framework/testing/review-screen/'.ThrowawayRoot::segment());
    File::ensureDirectoryExists($this->accounts);
    app(UserGroupRepository::class)->path($this->accounts.'/groups.yaml');
    app(RoleRepository::class)->path($this->accounts.'/roles.yaml');

    Config::set('aether-listings-management.reviews.enabled', true);
    $provider = app()->getProvider(ServiceProvider::class);
    if (! $provider instanceof ServiceProvider) {
        throw new RuntimeException('aether-listings-management is not installed');
    }

    // The routes were read at boot, so mount the ones this boot adds as Statamic mounts any add-on's
    $routes = new ReflectionProperty(Statamic::class, 'cpRoutes');
    $before = count((array) $routes->getValue());
    $provider->bootAddon();
    $added = array_slice((array) $routes->getValue(), $before);

    expect($added)->not->toBeEmpty();

    $prefix = config('statamic.cp.route');
    if (! is_string($prefix)) {
        throw new RuntimeException('statamic.cp.route is not a string');
    }

    // Mount them into an empty collection of their own. Under a route cache (CI runs
    // `route:cache`) the router holds a compiled collection that never refreshes its names,
    // so a route added to it later is not found by name.
    $router = app('router');
    $existing = $router->getRoutes();
    $router->setRoutes(new RouteCollection);

    Route::middleware('statamic.cp')->name('statamic.cp.')->prefix($prefix)->group(static function () use ($added): void {
        Route::middleware('statamic.cp.authenticated')->group(static function () use ($added): void {
            foreach ($added as $mount) {
                if (! is_callable($mount)) {
                    throw new RuntimeException('A pushed Control Panel route group is not callable');
                }

                $mount();
            }
        });
    });

    // Then put them before every route the application already had, so no catch-all answers first
    $combined = new RouteCollection;
    foreach ([...$router->getRoutes()->getRoutes(), ...$existing->getRoutes()] as $route) {
        $combined->add($route);
    }

    $router->setRoutes($combined);

    $migrations = \dirname((string) (new ReflectionClass(ServiceProvider::class))->getFileName(), 2).'/database/migrations';
    Artisan::call('migrate', ['--path' => [$migrations.'/shared', $migrations.'/reviews'], '--realpath' => true, '--force' => true]);

    // `pages` is what the navigation in the site's error view reads when a request is refused
    foreach (['organizations', 'people', 'clinical_locations', 'pages'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->title($handle);
        $collection->sites(['default']);

        if ($handle === 'organizations' || $handle === 'pages') {
            $collection->structureContents(['root' => false]);
        }

        $collection->saveQuietly();
    }

    foreach (['brand', 'cardiology', 'dermatology'] as $id) {
        reviewScreenEntry('organizations', 'organization', $id);
    }

    $structure = CollectionFacade::findByHandle('organizations')?->structure();
    $tree = $structure instanceof CollectionStructure ? $structure->in('default') ?? $structure->makeTree('default') : null;
    if (! $tree instanceof Tree) {
        throw new RuntimeException('The organizations collection has no tree');
    }

    $tree->tree([['entry' => 'brand', 'children' => [['entry' => 'cardiology'], ['entry' => 'dermatology']]]]);
    $tree->saveQuietly();

    reviewScreenGroup('cardiology_staff', 'cardiology');
    reviewScreenGroup('dermatology_staff', 'dermatology');
    reviewScreenGroup('brand_staff', 'brand');

    reviewScreenRole('employee', ['access cp']);
    reviewScreenRole('reviewer', ['access cp', 'view reviews', 'acknowledge reviews']);

    reviewScreenEntry('clinical_locations', 'location', 'heart-clinic', ['brand_organization' => ['cardiology']]);
    reviewScreenEntry('clinical_locations', 'location', 'skin-clinic', ['brand_organization' => ['dermatology']]);

    withoutVite();
    withoutMiddleware(ValidateCsrfToken::class);
});

afterEach(function (): void {
    File::deleteDirectory($this->accounts);
});

it('boots with reviews off and organization scoping on', function (): void {
    // Either one switched in the site's configuration fails here
    expect($this->booted)->toBe([
        'reviews' => false,
        'unscoped' => false,
        'scope' => OrganizationEntryScope::class,
    ]);
});

it('lists and counts only the reviews of the clinic in scope', function (): void {
    reviewScreenReview('heart-one', 'heart-clinic');
    reviewScreenReview('heart-two', 'heart-clinic');
    reviewScreenReview('skin-one', 'skin-clinic');

    actingAs(reviewScreenUser('cardiology-reader', ['cardiology_staff'], ['reviewer']));

    get(reviewScreenUrl('reviews'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            // The add-on's page is not a file the site's page finder knows
            ->component('listings-management::Reviews', false)
            ->where('unconfigured', false)
            ->where('list.total', 2)
            ->where('list.rows', fn (mixed $rows): bool => reviewScreenSorted(reviewScreenPluck($rows, 'reviewId')) === ['heart-one', 'heart-two'])
            ->where('options.locations', fn (mixed $options): bool => reviewScreenPluck($options, 'value') === ['heart-clinic'])
            ->etc());
});

it('lists the other clinic for its own staff, so the screen is not simply empty', function (): void {
    reviewScreenReview('heart-one', 'heart-clinic');
    reviewScreenReview('skin-one', 'skin-clinic');

    actingAs(reviewScreenUser('dermatology-reader', ['dermatology_staff'], ['reviewer']));

    get(reviewScreenUrl('reviews'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.total', 1)
            ->where('list.rows', fn (mixed $rows): bool => reviewScreenPluck($rows, 'reviewId') === ['skin-one'])
            ->where('options.locations', fn (mixed $options): bool => reviewScreenPluck($options, 'value') === ['skin-clinic'])
            ->etc());
});

it('refuses a direct request for a review outside the user\'s scope', function (): void {
    $mine = reviewScreenReview('heart-one', 'heart-clinic');
    $theirs = reviewScreenReview('skin-one', 'skin-clinic');

    actingAs(reviewScreenUser('cardiology-reader', ['cardiology_staff'], ['reviewer']));

    post(reviewScreenUrl('reviews.acknowledge'), ['location' => $theirs->location, 'review' => $theirs->reviewId])
        ->assertForbidden();

    expect(app(ReviewStore::class)->state($theirs->location, $theirs->reviewId)->acknowledgedAt)->toBeNull();

    // The same request for the clinic's own review goes through
    post(reviewScreenUrl('reviews.acknowledge'), ['location' => $mine->location, 'review' => $mine->reviewId])
        ->assertRedirect();

    expect(app(ReviewStore::class)->state($mine->location, $mine->reviewId)->acknowledgedBy)->toBe('cardiology-reader');
});

it('shows nothing to a user without review permission, whatever their organization', function (?string $group): void {
    $review = reviewScreenReview('heart-one', 'heart-clinic');

    actingAs(reviewScreenUser('no-reviews', $group === null ? [] : [$group], ['employee']));

    get(reviewScreenUrl('reviews'))->assertForbidden();

    post(reviewScreenUrl('reviews.acknowledge'), ['location' => $review->location, 'review' => $review->reviewId])
        ->assertForbidden();
})->with([
    'the clinic\'s own organization' => ['cardiology_staff'],
    'another clinic\'s organization' => ['dermatology_staff'],
    'the brand' => ['brand_staff'],
    'no organization' => [null],
]);

it('shows no reviews and the configuration message when no scope is bound', function (): void {
    $review = reviewScreenReview('heart-one', 'heart-clinic');
    $user = reviewScreenUser('cardiology-reader', ['cardiology_staff'], ['reviewer']);

    app()->offsetUnset(EntryScope::class);

    actingAs($user);

    // `unconfigured` is what makes the page show its configuration alert in place of the list
    get(reviewScreenUrl('reviews'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('unconfigured', true)
            ->where('list', null)
            ->where('options', null)
            ->etc());

    post(reviewScreenUrl('reviews.acknowledge'), ['location' => $review->location, 'review' => $review->reviewId])
        ->assertForbidden();

    expect(app(Access::class)->isUnconfigured($user))->toBeTrue()
        ->and(Gate::forUser($user)->inspect('viewAny', StoredReview::class)->message())->toBe(Access::UNCONFIGURED);
});
