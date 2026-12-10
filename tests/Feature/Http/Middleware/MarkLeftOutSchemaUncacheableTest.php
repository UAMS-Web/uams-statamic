<?php

declare(strict_types=1);

use App\Http\Middleware\MarkLeftOutSchemaUncacheable;
use App\Providers\SchemaStaticCacheServiceProvider;
use App\Services\SchemaTemplates\SchemaJsonLdOutputCache;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Statamic\StaticCaching\Cachers\ApplicationCacher;
use Statamic\StaticCaching\Middleware\Cache as StaticCacheMiddleware;
use Statamic\StaticCaching\NoCache\Session as NoCacheSession;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;

// cspell:ignore Cachers (Statamic's `Statamic\StaticCaching\Cachers` namespace)

/**
 * A page whose JSON-LD was left out is kept out of Statamic's static cache (#1927).
 *
 * The middleware adds `X-Statamic-Uncacheable` when the request carries
 * {@see SchemaJsonLdOutputCache::LEFT_OUT_ATTRIBUTE}. The header only works if
 * the middleware runs inside Statamic's static cache middleware, so the order
 * on a frontend route is pinned too, and one test drives the real static cache
 * middleware around a cacher that records each page it is asked to store.
 *
 * @command  php artisan test --compact tests/Feature/Http/Middleware/MarkLeftOutSchemaUncacheableTest.php
 */
uses(TestCase::class);

covers(MarkLeftOutSchemaUncacheable::class, SchemaStaticCacheServiceProvider::class);

/**
 * Run the middleware around a page that did or did not leave its JSON-LD out.
 */
function leftOutSchemaResponse(bool $leftOut): SymfonyResponse
{
    $request = Request::create('http://localhost/left-out-probe');

    return (new MarkLeftOutSchemaUncacheable)->handle($request, function (Request $inner) use ($leftOut): Response {
        if ($leftOut) {
            $inner->attributes->set(SchemaJsonLdOutputCache::LEFT_OUT_ATTRIBUTE, true);
        }

        return new Response('<html><body>page</body></html>');
    });
}

/**
 * How many times Statamic's static cache middleware stores a page rendered
 * through this middleware, with or without its JSON-LD left out.
 */
function leftOutSchemaStoredCount(bool $leftOut): int
{
    $stored = 0;
    $cacher = new class(Cache::store(), ['base_url' => 'http://localhost'], function () use (&$stored): void {
        $stored++;
    }) extends ApplicationCacher
    {
        /**
         * @param  array<string, string>  $config
         * @param  Closure(): void  $onStore
         */
        public function __construct(Repository $cache, array $config, private readonly Closure $onStore)
        {
            parent::__construct($cache, $config);
        }

        public function cachePage(Request $request, $content): void
        {
            ($this->onStore)();
        }
    };
    $request = Request::create('http://localhost/left-out-probe-'.($leftOut ? 'out' : 'in'));

    (new StaticCacheMiddleware($cacher, app(NoCacheSession::class)))->handle(
        $request,
        fn (Request $outer): SymfonyResponse => (new MarkLeftOutSchemaUncacheable)->handle(
            $outer,
            function (Request $inner) use ($leftOut): Response {
                if ($leftOut) {
                    $inner->attributes->set(SchemaJsonLdOutputCache::LEFT_OUT_ATTRIBUTE, true);
                }

                return new Response('<html><body>page</body></html>');
            }
        )
    );

    return $stored;
}

it('marks the response uncacheable when the JSON-LD was left out', function (): void {
    expect(leftOutSchemaResponse(true)->headers->get('X-Statamic-Uncacheable'))->toBe('true');
});

it('leaves a page with its JSON-LD cacheable', function (): void {
    expect(leftOutSchemaResponse(false)->headers->has('X-Statamic-Uncacheable'))->toBeFalse();
});

it('keeps the static cache from storing a page whose JSON-LD was left out', function (): void {
    expect(leftOutSchemaStoredCount(true))->toBe(0)
        ->and(leftOutSchemaStoredCount(false))->toBe(1);
});

it('runs inside the static cache middleware on a frontend route', function (): void {
    $route = app('router')->getRoutes()->match(Request::create('/left-out-probe'));
    $middleware = array_values(array_filter(
        app('router')->gatherRouteMiddleware($route),
        is_string(...)
    ));

    $cache = array_search(StaticCacheMiddleware::class, $middleware, true);
    $guard = array_search(MarkLeftOutSchemaUncacheable::class, $middleware, true);

    expect($cache)->toBeInt()
        ->and($guard)->toBeInt()
        ->and($guard > $cache)->toBeTrue();
});
