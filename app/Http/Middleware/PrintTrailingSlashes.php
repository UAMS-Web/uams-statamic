<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Statamic\Facades\URL;
use Statamic\Statamic;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prints internal addresses with a trailing slash on public pages, as the
 * WordPress sites did (#2861).
 *
 * Statamic's setting is global and static. It is on only while a `GET` or
 * `HEAD` request is answered: turned on at boot, it also changes how add-ons
 * register their routes (a sub-site prefix becomes `/health//search`), what
 * the control panel and console commands store, and what form posts compare.
 * Files, query strings, anchors and external links are left as they are.
 * A redirect's destination gets the slash back here, since Laravel's
 * `redirect()->to()` trims it.
 */
final class PrintTrailingSlashes
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodCacheable() || Statamic::isCpRoute()) {
            return $next($request);
        }

        $before = URL::isEnforcingTrailingSlashes();

        URL::enforceTrailingSlashes();

        try {
            $response = $next($request);

            if ($response instanceof RedirectResponse) {
                $response->setTargetUrl(URL::tidy($response->getTargetUrl()));
            }

            return $response;
        } finally {
            URL::enforceTrailingSlashes($before);
        }
    }
}
