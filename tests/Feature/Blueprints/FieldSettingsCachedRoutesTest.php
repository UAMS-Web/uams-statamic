<?php

declare(strict_types=1);

use App\Http\Middleware\TrustHosts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Facades\User;
use Tests\Support\StacheIsolatedTestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\withoutMiddleware;

uses(StacheIsolatedTestCase::class);

/*
 * The blueprint editor opens a field's settings on a deployment that caches its
 * routes and limits its trusted hosts (#2131).
 *
 * `aether-form-settings` v0.7.0 matched the field-settings request's `Referer`
 * against the routes with a request built from the referer's path alone, whose
 * host is `localhost`. A cached route table reads that host while matching, and
 * the host guard refused it, so every `POST /cp/fields/edit` sent from a
 * blueprint page answered 400 `Bad request.`. v0.7.1 matches on the request's
 * own host (UAMS-Web/aether-form-settings#229).
 *
 * Tests run with the routes uncached and the host guard off, the two conditions
 * that hid the defect, so each test here compiles the route table and switches
 * the guard on for a non-`localhost` application URL.
 *
 * @command php artisan test --compact tests/Feature/Blueprints/FieldSettingsCachedRoutesTest.php
 */

const FIELD_SETTINGS_HOST = 'https://site.example.test';

const FIELD_SETTINGS_REFERER = FIELD_SETTINGS_HOST.'/cp/fields/blueprints/collections/people/person/edit';

/**
 * The body the blueprint editor sends to open a `text` field's settings.
 *
 * @return array{type: string, reference: bool, values: array<string, mixed>}
 */
function fieldSettingsPayload(): array
{
    return [
        'type' => 'text',
        'reference' => false,
        'values' => [
            'type' => 'text',
            'display' => 'Entry Title',
            'instructions' => 'This value is only used in the control panel.',
            'validate' => ['required', 'sometimes'],
            'localizable' => false,
            'width' => 100,
            'handle' => 'title',
        ],
    ];
}

/**
 * Persist a super user, who may edit every blueprint.
 */
function fieldSettingsSuperUser(): FileStatamicUser
{
    $user = User::make();
    Assert::assertInstanceOf(FileStatamicUser::class, $user);

    $user->id((string) Str::uuid());
    $user->email('field-settings-'.Str::uuid().'@example.test');
    $user->makeSuper();
    $user->save();

    return $user;
}

beforeEach(function (): void {
    // Serve the site from a host other than `localhost`, as a deployment does
    config(['app.url' => FIELD_SETTINGS_HOST]);

    // Switch the host guard on, as it is outside local development and tests
    app()->bind(TrustHosts::class, fn (Application $app): TrustHosts => new class($app) extends TrustHosts
    {
        #[Override]
        protected function shouldSpecifyTrustedHosts(): bool
        {
            return true;
        }
    });

    // Match routes through a compiled table, as `php artisan route:cache` leaves it. A run
    // after `route:cache` (the CI chain caches its routes) already holds a compiled table.
    $router = app(Router::class);
    $routes = $router->getRoutes();

    if ($routes instanceof RouteCollection) {
        $router->setCompiledRoutes($routes->compile());
    }

    Assert::assertInstanceOf(CompiledRouteCollection::class, $router->getRoutes());

    withoutMiddleware(PreventRequestForgery::class);
    actingAs(fieldSettingsSuperUser());
});

afterEach(function (): void {
    // The trusted hosts are static on the request class, so clear them for the next test
    Request::setTrustedHosts([]);
});

it('matches routes through a compiled table with the host guard on', function (): void {
    expect(app(Router::class)->getRoutes())->toBeInstanceOf(CompiledRouteCollection::class);

    // The guard refuses a host the site does not serve, so it is on in this test
    $this->postJson('https://untrusted.example.test/cp/fields/edit', fieldSettingsPayload())
        ->assertStatus(400);
})->coversNothing();

it("opens a field's settings from a collection blueprint page", function (): void {
    $this->withHeaders(['Referer' => FIELD_SETTINGS_REFERER])
        ->postJson(FIELD_SETTINGS_HOST.'/cp/fields/edit', fieldSettingsPayload())
        ->assertOk()
        ->assertJsonPath('fieldtype.handle', 'text');
})->coversNothing();

it("opens a field's settings with no referer", function (): void {
    $this->postJson(FIELD_SETTINGS_HOST.'/cp/fields/edit', fieldSettingsPayload())
        ->assertOk()
        ->assertJsonPath('fieldtype.handle', 'text');
})->coversNothing();
