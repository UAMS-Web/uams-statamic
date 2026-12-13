<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Statamic\Auth\File\User as FileUser;
use Statamic\Contracts\Auth\RoleRepository;
use Statamic\Facades\User;
use Tests\Support\StacheIsolatedTestCase;
use Tests\Support\ThrowawayRoot;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\withoutMiddleware;

uses(StacheIsolatedTestCase::class);

/**
 * The site's half of the listing sync's Control Panel pages (#423): the add-on
 * builds the settings page and the activity log behind `manage listing sync`,
 * and this site decides who holds it and which silos exist.
 *
 * The roles are read from a copy of `resources/users/roles.yaml`, so these
 * cases check the permissions the site ships rather than a role made here.
 * The modes the settings page saves go to a throwaway state directory. The
 * cases check site configuration and name no class, so each is marked
 * `->coversNothing()`.
 */

/**
 * A saved user holding one role from the site's roles file.
 */
function listingSyncSetupUser(string $role): FileUser
{
    $user = User::make();
    if (! $user instanceof FileUser) {
        throw new RuntimeException('User::make() did not make a file user');
    }

    // A user's permissions are cached by id, so each role gets its own user
    $user->id('listing-sync-'.$role);
    $user->email('listing-sync-'.$role.'@example.test');
    $user->assignRole($role);
    $user->saveQuietly();

    return $user;
}

beforeEach(function (): void {
    $root = storage_path('framework/testing/listing-sync-setup/'.ThrowawayRoot::segment());
    File::ensureDirectoryExists($root.'/state');
    File::copy(resource_path('users/roles.yaml'), $root.'/roles.yaml');
    app(RoleRepository::class)->path($root.'/roles.yaml');

    // The add-on binds its mode store lazily, so the state path set here is the one it reads
    Config::set('aether-listings-management.state_path', $root.'/state');
    withoutMiddleware(PreventRequestForgery::class);
});

it('shows the listings manager the sync settings and the activity log', function (): void {
    actingAs(listingSyncSetupUser('listings_manager'));

    get(mustBeString(cp_route('listings-management.settings'), 'the listings-management.settings route'))->assertOk();
    get(mustBeString(cp_route('listings-management.activity'), 'the listings-management.activity route'))->assertOk();
})->coversNothing();

it('shows an editor without the permission neither page', function (): void {
    actingAs(listingSyncSetupUser('editor'));

    // As JSON, so the Control Panel answers a refused page with its status rather than a redirect
    getJson(mustBeString(cp_route('listings-management.settings'), 'the listings-management.settings route'))->assertForbidden();
    getJson(mustBeString(cp_route('listings-management.activity'), 'the listings-management.activity route'))->assertForbidden();
})->coversNothing();

it('applies a silo mode saved on the settings page to the next run', function (): void {
    actingAs(listingSyncSetupUser('listings_manager'));

    expect(app(Silos::class)->modes)->not->toHaveKey('baptist-health');

    post(mustBeString(cp_route('listings-management.settings.update'), 'the listings-management.settings.update route'), ['modes' => ['baptist-health' => 'dry-run']])->assertRedirect();

    // The next run resolves the silos again, as a queued job does
    app()->forgetInstance(Silos::class);

    expect(app(Silos::class)->modes)->toHaveKey('baptist-health', 'dry-run');
})->coversNothing();

it('defines the three brand silos with their account groups read from the environment', function (): void {
    $silos = app(Silos::class)->silos;

    expect(array_keys($silos))->toBe(['uams', 'arkansas-childrens', 'baptist-health'])
        ->and(array_map(static fn (array $silo): ?string => $silo['brand'], $silos))->toBe([
            'uams' => null,
            'arkansas-childrens' => 'arkansas-childrens',
            'baptist-health' => 'baptist-health',
        ]);

    // No account group or credential value is written into the site's config file
    $source = (string) file_get_contents(config_path('aether-listings-management.php'));
    expect(preg_match_all("/env\\('BUSINESS_PROFILE_[A-Z_]+_ACCOUNT', ''\\)/", $source))->toBe(6)
        ->and(preg_match('#accounts/[0-9]#', $source))->toBe(0);
})->coversNothing();
