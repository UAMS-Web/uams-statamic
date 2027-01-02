<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Accounts\FrontEndAccounts;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers "not found" at the account addresses of a site that has no front-end
 * accounts (UAMS-Web/uams-statamic#2947).
 *
 * The Control Panel has sign-in addresses of its own, which are not touched. Its
 * "send password reset" action does mail a link to the public reset page, so while no
 * site has accounts that link goes on to the Control Panel's reset page instead.
 */
final class CloseFrontEndAccounts
{
    /**
     * The public account addresses of Statamic and of the course add-on, which every site shares.
     */
    private const array SHARED_ROUTES = [
        'statamic.login',
        'statamic.register',
        'statamic.profile',
        'statamic.password',
        'statamic.password.email',
        'statamic.password.reset.action',
        'statamic.passkeys.options',
        'statamic.passkeys.login',
        'statamic.aether-lms.enroll',
        'statamic.aether-lms.complete',
        'statamic.aether-lms.quiz',
    ];

    /**
     * A classifieds poster's own pages, which belong to one site.
     */
    private const string SITE_ROUTES = 'classifieds.listings.*';

    /**
     * Close the address, or hand the request on.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the stack.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // A page of one site follows that site
        if ($request->routeIs(self::SITE_ROUTES)) {
            abort_unless(FrontEndAccounts::onCurrentSite(), 404);
        }

        // An address all sites share stays open while any of them has accounts
        if (FrontEndAccounts::onAnySite()) {
            return $next($request);
        }

        abort_if($request->routeIs(self::SHARED_ROUTES), 404);

        // Keep the link an administrator sent an editor working
        if ($request->routeIs('statamic.password.reset')) {
            abort_unless(Route::has('statamic.cp.password.reset'), 404);

            return redirect()->route('statamic.cp.password.reset', [
                ...$request->query(),
                'token' => $request->route('token'),
            ]);
        }

        return $next($request);
    }
}
