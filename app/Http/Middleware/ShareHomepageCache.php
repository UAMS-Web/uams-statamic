<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\SharedHomepageRender;
use App\Support\Http\StatamicPreviewToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Statamic\Contracts\Tokens\Token;
use Statamic\Facades\Site;
use Statamic\Sites\Site as SiteModel;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\Cachers\ApplicationCacher;
use Statamic\StaticCaching\Cachers\NullCacher;
use Statamic\StaticCaching\Middleware\Cache;
use Statamic\StaticCaching\NoCache\Session;
use Statamic\StaticCaching\Replacer;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use UnexpectedValueException;

// cspell:ignore Cachers (Statamic's cache implementation namespace).

final class ShareHomepageCache extends Cache
{
    private const array SHARED_PATHS = [
        '/',
        '/about',
        '/about/vision-mission-core-values',
        '/people/cam-patterson',
    ];

    public function __construct(
        private readonly Cacher $homepageCacher,
        private readonly Session $homepageSession,
        private readonly SharedHomepageRender $sharedRender,
    ) {
        parent::__construct($homepageCacher, $homepageSession);
    }

    /**
     * @param  Request  $request
     * @param  Closure(Request): SymfonyResponse  $next
     */
    public function handle(
        $request,
        Closure $next,
    ): SymfonyResponse {
        // A signed-in visitor gets a page rendered for them, on every address, and it is never saved.
        if (! $this->homepageCacher instanceof NullCacher && $request->user() !== null && \in_array(
            $request->method(),
            ['GET', 'HEAD'],
            // Request::method() returns a string. Neither allowed method is numeric, so loose comparison gives the same result.
            // @pest-mutate-ignore: TrueToFalse
            true
        )) {
            $response = $next($request);
            if ($response instanceof Response) {
                foreach (Config::array('statamic.static_caching.replacers') as $replacer) {
                    if (\is_string($replacer) && is_a($replacer, Replacer::class, true)) {
                        $instance = app($replacer);
                        if ($instance instanceof Replacer) {
                            $instance->replaceInCachedResponse($response);
                        }
                    }
                }
            }

            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('X-Statamic-Uncacheable', 'true');

            return $response;
        }

        if (! $this->homepageCacher instanceof ApplicationCacher || ! $this->isSharedPage($request)) {
            return $this->handleNormally($request, $next);
        }

        if (! $this->canShare($request)) {
            return $this->handleNormally($request, $next);
        }

        $url = $this->homepageCacher->getUrl($request);
        if (! \is_string($url) || $this->homepageCacher->isExcluded($url)) {
            return $this->handleNormally($request, $next);
        }

        // Statamic calls this under its page lock after checking for a cached page.
        return $this->handleNormally($request, function (Request $request) use ($next, $url): SymfonyResponse {
            $generation = $this->sharedRender->generation();
            $shared = $this->sharedRender->get($request, $url, $generation);
            if ($shared instanceof Response) {
                return $shared;
            }

            $response = $next($request);
            if ($response instanceof Response && $this->homepageSession->regions()->isEmpty()) {
                $this->sharedRender->put($request, $response, $url, $generation);
            }

            return $response;
        });
    }

    /**
     * @param  Closure(Request): SymfonyResponse  $next
     */
    private function handleNormally(
        Request $request,
        Closure $next,
    ): SymfonyResponse {
        $response = parent::handle($request, $next);
        if (! $response instanceof SymfonyResponse) {
            throw new UnexpectedValueException('The Statamic cache did not return an HTTP response.');
        }

        return $response;
    }

    private function isSharedPage(Request $request): bool
    {
        // The slashed address is the one internal links use (#2861).
        $path = '/'.trim($request->getPathInfo(), '/');

        // Both are strings. Every allowed path begins with a slash, so loose comparison gives the same result.
        // @pest-mutate-ignore: TrueToFalse
        if (! \in_array($path, self::SHARED_PATHS, true)) {
            return false;
        }

        $site = Site::current();
        $default = Site::default();

        return $site instanceof SiteModel && $default instanceof SiteModel && $site->handle() === $default->handle();
    }

    private function canShare(Request $request): bool
    {
        return $request->isMethod('GET')
            && $request->getQueryString() === null
            && $request->cookies->count() === 0
            && ! $request->headers->has('Cookie')
            && ! $request->headers->has('Authorization')
            && ! $request->headers->has('Range')
            && ! $request->ajax()
            && ! $request->expectsJson()
            && ! StatamicPreviewToken::from($request) instanceof Token;
    }
}
