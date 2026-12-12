<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Sites\Site as SiteInstance;
use Tests\Support\StacheIsolatedTestCase;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaSiteDefaultsController;
use UAMSWeb\Aether\Schema\Templates\SchemaSiteDefaultsRepository;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

uses(StacheIsolatedTestCase::class, MockeryPHPUnitIntegration::class);

covers(SchemaSiteDefaultsController::class);

/**
 * `SchemaSiteDefaultsController` shows and saves the Schema Templates defaults of the site selected
 * in the Control Panel (UAMS-Web/uams-statamic#849).
 *
 * The repository is replaced by a mock, so the real `resources/addons` file is never read or
 * written. The acting user is never saved, so nothing is written to the `users` submodule.
 *
 * @command  php artisan test --compact tests/Feature/Http/Controllers/CP/SchemaTemplates/SchemaSiteDefaultsControllerTest.php
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);
    withoutVite();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('site-defaults-user');
    $user->email('site-defaults@example.test');
    $user->makeSuper();

    actingAs($user);

    // The entry pickers on the form list this collection
    Collection::make('schema_objects')->save();
});

/**
 * Replace the repository, configured by the caller.
 *
 * @param  Closure(MockInterface): mixed  $expect
 */
function siteDefaultsRepository(Closure $expect): void
{
    app()->instance(SchemaSiteDefaultsRepository::class, Mockery::mock(SchemaSiteDefaultsRepository::class, $expect));
}

/**
 * The URL of a site defaults route.
 */
function siteDefaultsRoute(string $action): string
{
    return mustBeString(cp_route('schema-templates.site-defaults.'.$action), 'the route');
}

/**
 * Select a site whose handle the site object holds as the given value.
 */
function siteDefaultsSelectHandle(mixed $handle): void
{
    Site::setSites(['default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US']]);
    new ReflectionProperty(SiteInstance::class, 'handle')->setValue(mustBe(SiteInstance::class, Site::selected(), 'the selected site'), $handle);
}

it('shows the selected site\'s saved defaults on the form', function (): void {
    siteDefaultsRepository(fn (MockInterface $mock) => $mock->expects('get')->with('default')->andReturns(['enabled' => 'false']));

    $response = getJson(siteDefaultsRoute('edit'));
    $response->assertOk();
    $form = mustBeArray($response->json(), 'the form');

    expect($form['title'] ?? null)->toBe('Schema Templates: Site Defaults')
        ->and($form['icon'] ?? null)->toBe('earth')
        ->and($form['submitUrl'] ?? null)->toBe(siteDefaultsRoute('update'))
        ->and(data_get($form, 'values.enabled'))->toBe('false');
});
