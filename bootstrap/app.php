<?php

declare(strict_types=1);

use App\Http\Middleware\AllowWayfindingApp;
use App\Http\Middleware\CloseFrontEndAccounts;
use App\Http\Middleware\NormalizeFormLineBreaks;
use App\Http\Middleware\PrintTrailingSlashes;
use App\Http\Middleware\ReportPageCacheMode;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustHosts;
use App\Support\ContentMirror;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustHosts as BaseTrustHosts;
use Statamic\Yaml\ParseException;

// Configure the application
$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Register listeners only through `EventServiceProvider::$listen`, so each
    // runs once and in the order listed there (UAMS-Web/uams-statamic-archive#3225, UAMS-Web/uams-statamic-archive#3240)
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        // Refuse a request for an address the site does not serve (UAMS-Web/uams-statamic-archive#3014), with the
        // app's own guard in place of Laravel's so the allowed list includes the
        // published redirect domains and the refusal happens before anything else
        $middleware->trustHosts();
        $middleware->replace(BaseTrustHosts::class, TrustHosts::class);

        // Add security headers middleware
        $middleware->append(SecurityHeaders::class);

        // Let the wayfinding app read the campus wayfinding endpoints. Global rather than on their
        // routes, so it also answers a preflight request, which no route takes (#2466)
        $middleware->append(AllowWayfindingApp::class);

        // Print internal addresses with a trailing slash on public responses (#2861). Global
        // because the sitemap routes are in `web` only, not `statamic.web`.
        $middleware->append(PrintTrailingSlashes::class);

        // The vanity redirect domains' requests (UAMS-Web/uams-statamic-archive#2813) are answered by
        // the `uams-web/aether-redirects` add-on, whose provider pushes its own global
        // middleware after this stack, so they are not registered here (#398).

        // The WordPress ugly-permalink redirects (`?p=` / `?page_id=`) are not registered here
        // either: that add-on puts its middleware at the front of `statamic.web`, ahead of the
        // entry access gate (#2200).

        // Report the page cache mode in an `X-Page-Cache` header (#2142). Prepended so it
        // wraps Statamic's cache middleware, which `statamic.web` gains when Statamic boots.
        $middleware->prependToGroup('statamic.web', ReportPageCacheMode::class);

        // Count a line break in a form answer as one character, as the page does (#2894). The
        // middleware acts only on Statamic's form route, which is in this group.
        $middleware->appendToGroup('web', NormalizeFormLineBreaks::class);

        // Close the account addresses where front-end accounts are off (#2947)
        $middleware->appendToGroup('web', CloseFrontEndAccounts::class);

        // The entry access gate is not registered here: `uams-web/aether-publishing` puts its
        // `ProtectEntry` ahead of Statamic's own middleware in `statamic.web`, after the redirects
        // above, and its marker inside the static cache (#2056).

        // Exempt the knowledge base engagement beacons (UAMS-Web/uams-statamic-archive#286 ratings, UAMS-Web/uams-statamic-archive#287 views)
        // from CSRF. They are posted from JavaScript on article pages that may be
        // served from the static cache, so no fresh per-session token is available
        // to embed; the endpoints change only a public engagement counter, and are
        // guarded instead by per-session repeat prevention, bot filtering, and the
        // `kb-engagement` rate limiter. The routes and the limiter are registered by
        // uams-web/aether-knowledge-base (#1619); the exemption stays here as well.
        $middleware->validateCsrfTokens(except: [
            '!/kb/articles/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Name a torn test content mirror as the cause when a request fails on a YAML parse
        // error (UAMS-Web/uams-statamic-archive#2762). Outside the test env the mirror is content/ itself, so this never fires.
        $exceptions->map(function (ParseException $exception): Throwable {
            $diagnosis = ContentMirror::parseFailureDiagnosis($exception);

            return $diagnosis === null ? $exception : new RuntimeException($diagnosis, 0, $exception);
        });
    })->create();

// Return the application
return $app;
