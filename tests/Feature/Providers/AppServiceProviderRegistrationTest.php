<?php

declare(strict_types=1);

use App\Policies\CustomUserPolicy;
use App\Services\LinkHealth\LinkClassifier;
use App\Services\LinkHealth\LinkKind;
use App\Support\Forms\MultisiteSubmissionSite;
use App\Support\Imaging\BrandLogoRasterizer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Permission;
use Statamic\Facades\Site as SiteFacade;
use Statamic\Policies\UserPolicy;
use Statamic\Sites\Site;
use Statamic\Stache\Query\EntryQueryBuilder;
use Tests\TestCase;
use UAMSWeb\Aether\Forms\Settings\Contracts\SubmissionSite;
use UAMSWeb\Aether\FrontendUsers\Http\Controllers\ShowResetPasswordForm;

uses(TestCase::class);

/**
 * What `App\Providers\AppServiceProvider` registers and boots, read back from the
 * container, the router, the rate limiter and Statamic's permission registry
 * (UAMS-Web/uams-statamic#869).
 *
 * @command php artisan test --compact tests/Feature/Providers/AppServiceProviderRegistrationTest.php
 */

/**
 * A site stand-in that reports only its absolute URL.
 */
function appProviderSite(mixed $url): Site
{
    $site = Mockery::mock(Site::class);
    $site->shouldReceive('absoluteUrl')->andReturn($url);

    return $site;
}

it('binds the site implementations of the add-on contracts', function (string $contract, string $implementation): void {
    /** @var class-string $implementation */
    expect(app($contract))->toBeInstanceOf($implementation);
})->with([
    'the user policy' => [UserPolicy::class, CustomUserPolicy::class],
    'the submission site' => [SubmissionSite::class, MultisiteSubmissionSite::class],
]);

// The ids are read from the Stache's key index; `get()` hydrated every entry on every site,
// so a one-entry scan cost as much as a full one (UAMS-Web/uams-statamic#2214).
it('builds the link classifier from every served host and every entry id, hydrating no entry', function (): void {
    SiteFacade::shouldReceive('all')->andReturn(collect([
        appProviderSite('https://Main.Example.TEST/'),
        appProviderSite('https://other.example.test'),
        appProviderSite('https://main.example.test/de'),
        appProviderSite('/relative-only'),
        appProviderSite(null),
    ]));

    $query = Mockery::mock(EntryQueryBuilder::class);
    $query->shouldReceive('pluck')->once()->with('id')->andReturn(collect([
        'entry-one',
        null,
        42,
        'entry-two',
    ]));
    $query->shouldNotReceive('get');
    EntryFacade::shouldReceive('query')->andReturn($query);

    $classifier = app(LinkClassifier::class);

    $hosts = (new ReflectionProperty(LinkClassifier::class, 'servedHosts'))->getValue($classifier);
    $ids = (new ReflectionProperty(LinkClassifier::class, 'knownEntryIds'))->getValue($classifier);

    expect($hosts)->toBe(['main.example.test', 'other.example.test'])
        ->and($ids)->toBe(['entry-one' => true, 'entry-two' => true])
        ->and($classifier->classify('https://main.example.test/page'))->toBe(LinkKind::Internal)
        ->and($classifier->classify('entry-two', true))->toBe(LinkKind::EntryRelation);
});

it('keeps one brand-logo rasterizer, caching under the public web root', function (): void {
    $rasterizer = app(BrandLogoRasterizer::class);

    /** @var FilesystemAdapter $disk */
    $disk = (new ReflectionProperty(BrandLogoRasterizer::class, 'disk'))->getValue($rasterizer);

    expect(app(BrandLogoRasterizer::class))->toBe($rasterizer)
        ->and($disk->getConfig())->toMatchArray([
            'driver' => 'local',
            'root' => public_path(),
            'url' => '/',
            'visibility' => 'public',
        ]);
});

it('answers the emailed password-reset link with the add-on front-end form, throttled', function (): void {
    // `uams-web/aether-frontend-users` registers this route since #2334; this site's
    // provider no longer overrides it
    $route = Route::getRoutes()->getByName('statamic.password.reset');

    expect($route)->not->toBeNull()
        ->and($route?->uri())->toBe('!/auth/password/reset/{token}')
        ->and($route?->gatherMiddleware())->toContain('throttle:statamic.password-reset-form')
        ->and($route?->getActionName())->toBe(ShowResetPasswordForm::class);

    // The handler a request to the address actually reaches, which is what the emailed
    // link depends on; the collection can keep a replaced registration in its full list
    $matched = Route::getRoutes()->match(Request::create('/!/auth/password/reset/reset-token-1'));

    expect($matched->getActionName())->toBe(ShowResetPasswordForm::class)
        ->and($matched->getName())->toBe('statamic.password.reset');
});

it('hands the reset token to the front-end form', function (): void {
    // Match and run the route as the router does: under cached routes the action is a
    // serialized closure, which Route::run() unserializes and a direct call cannot
    $request = Request::create('/!/auth/password/reset/reset-token-1');
    $route = Route::getRoutes()->match($request);
    $view = $route->run();

    expect($view)->toBeInstanceOf(View::class);

    /** @var View $view */
    expect($view->name())->toBe('account.reset_password')
        ->and($view->getData())->toHaveKey('token', 'reset-token-1');
});

it('registers the field-trigger permission in its own group', function (): void {
    $permission = Permission::get('activate field triggers');

    expect($permission->label())->toBe('Activate field triggers')
        ->and($permission->group())->toBe('field_triggers');
});

it('limits the api to sixty requests a minute, keyed by user or address', function (): void {
    $limiter = RateLimiter::limiter('api');

    $anonymous = Request::create('/api/x', server: ['REMOTE_ADDR' => '203.0.113.9']);

    $signedIn = Request::create('/api/x');
    $signedIn->setUserResolver(fn () => new class implements Authenticatable
    {
        public function getAuthIdentifierName(): string
        {
            return 'id';
        }

        public function getAuthIdentifier(): mixed
        {
            return 'user-7';
        }

        public function getAuthPasswordName(): string
        {
            return 'password';
        }

        public function getAuthPassword(): string
        {
            return '';
        }

        public function getRememberToken(): string
        {
            return '';
        }

        public function setRememberToken($value): void {}

        public function getRememberTokenName(): string
        {
            return '';
        }
    });

    expect($limiter)->toBeInstanceOf(Closure::class);

    /** @var Closure(Request): Limit $limiter */
    /** @var Limit $anonymousLimit */
    $anonymousLimit = $limiter($anonymous);
    /** @var Limit $userLimit */
    $userLimit = $limiter($signedIn);

    expect($anonymousLimit->maxAttempts)->toBe(60)
        ->and($anonymousLimit->decaySeconds)->toBe(60)
        ->and($anonymousLimit->key)->toBe('203.0.113.9')
        ->and($userLimit->key)->toBe('user-7');
});
