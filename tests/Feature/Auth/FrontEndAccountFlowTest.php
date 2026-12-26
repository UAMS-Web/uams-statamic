<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Antlers;
use Tests\TestCase;
use UAMSWeb\Aether\FrontendUsers\Http\Controllers\ShowResetPasswordForm;
use UAMSWeb\Aether\FrontendUsers\ServiceProvider as FrontendUsersServiceProvider;

uses(TestCase::class);

/*
 * #206: the front-end account pages, as this site wires them.
 *
 * The member flow itself (registering, signing in and out, editing the profile, the
 * sign-in rate limit, the emailed reset link and the header account menu) is tested in
 * `uams-web/aether-frontend-users`, whose `tests/Integration/MemberAccountFlowTest.php`
 * maps each case this file used to carry to the add-on test that replaces it (#2336).
 * What stays here is what only this site decides: that the add-on is installed and owns
 * the reset address, and the profile page's signed-out branch.
 */

/*
 * The add-on is wired in: its provider is registered, and the emailed reset link's
 * address is answered by its handler, once, with Statamic's throttle kept.
 */
it('wires in the front-end users add-on and its reset route', function (): void {
    expect(app()->getProvider(FrontendUsersServiceProvider::class))->toBeInstanceOf(FrontendUsersServiceProvider::class);

    // Read the route a request reaches: the name lookup can still hold the replaced registration
    $route = Route::getRoutes()->match(Request::create('/!/auth/password/reset/reset-token-1'));

    expect($route->getName())->toBe('statamic.password.reset')
        ->and($route->uri())->toBe('!/auth/password/reset/{token}')
        ->and($route->getActionName())->toBe(ShowResetPasswordForm::class)
        ->and($route->gatherMiddleware())->toContain('throttle:statamic.password-reset-form');
});

/*
 * The profile page decides between a sign-in prompt and the two account forms on
 * `logged_out`, which the cascade publishes. It is asserted through the parser with the
 * flag supplied explicitly: rendering the view outside a request leaves the cascade
 * unpopulated, so `logged_out` is merely UNDEFINED there and the template silently takes
 * its signed-in branch. A render-and-eyeball check cannot tell that apart from a working
 * guard, which is why this drives the branch directly.
 */
it('shows a sign-in prompt on the profile page when signed out', function (): void {
    $template = (string) file_get_contents(servedResourcePath('views/pages/account_profile.antlers.html'));
    $body = str($template)->after('{{ if logged_out }}')->before('{{ else }}')->toString();

    $out = (string) Antlers::parse($body, ['logged_out' => true]);

    expect($out)->toContain('need to be signed in');
});
