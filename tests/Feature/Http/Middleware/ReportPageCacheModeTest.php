<?php

declare(strict_types=1);

use App\Http\Middleware\ReportPageCacheMode;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Support\Facades\Cache;
use Statamic\Facades\Token;
use Statamic\Http\Controllers\FrontendController;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\Cachers\ApplicationCacher;
use Statamic\StaticCaching\Cachers\NullCacher;
use Statamic\StaticCaching\Middleware\Cache as StaticCacheMiddleware;
use Statamic\StaticCaching\ResponseStatus;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

// cspell:ignore Cachers (Statamic's cache implementation namespace).

uses(TestCase::class);

covers(ReportPageCacheMode::class);

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'statamic.static_caching.strategy' => 'half',
    ]);

    $this->app->instance(Cacher::class, new ApplicationCacher(
        Cache::store(),
        ['base_url' => 'http://localhost'],
    ));
});

/**
 * Send a request through the reporter and Statamic's cache middleware, as `statamic.web` does.
 *
 * @param  array<string, string>  $headers  Headers the rendered page sets.
 */
function pageCacheModeRequest(string $path = '/bridge', string $method = 'GET', array $headers = []): SymfonyResponse
{
    $request = Request::create('http://localhost'.$path, $method);
    app()->instance('request', $request);

    $response = app(ReportPageCacheMode::class)->handle(
        $request,
        fn (Request $inner): SymfonyResponse => app(StaticCacheMiddleware::class)->handle(
            $inner,
            fn (): Response => new Response('<p>Captain Kirk on the bridge</p>', 200, $headers),
        ),
    );

    // The router fires this after every route middleware returns; the application cacher stores the page on it
    event(new ResponsePrepared($request, $response));

    return $response;
}

it('reports off when no page cache strategy is configured', function (): void {
    config(['statamic.static_caching.strategy' => null]);

    expect(pageCacheModeRequest()->headers->get(ReportPageCacheMode::HEADER))->toBe('off');
});

it('reports on for the request that stores the page and for the one served from it', function (): void {
    $stored = pageCacheModeRequest();

    // The header is set before the store completes, so it cannot ask the cacher
    expect(app(Cacher::class)->hasCachedPage(Request::create('http://localhost/bridge')))->toBeTrue();

    $served = mustBe(Response::class, pageCacheModeRequest(), 'the response served from the page cache');

    expect($stored->headers->get(ReportPageCacheMode::HEADER))->toBe('on')
        ->and($served->wasStaticallyCached())->toBeTrue()
        ->and($served->headers->get(ReportPageCacheMode::HEADER))->toBe('on');
});

it('reports bypassed for a page marked uncacheable, even when a cached copy exists', function (): void {
    pageCacheModeRequest('/sickbay');

    // A signed-in visitor's page carries this marker and skips the cached copy
    $response = app(ReportPageCacheMode::class)->handle(
        Request::create('http://localhost/sickbay'),
        fn (): Response => new Response('<p>Dr. McCoy</p>', 200, ['X-Statamic-Uncacheable' => 'true']),
    );

    expect(app(Cacher::class)->hasCachedPage(Request::create('http://localhost/sickbay')))->toBeTrue()
        ->and($response->headers->get(ReportPageCacheMode::HEADER))->toBe('bypassed');
});

it('reports bypassed for each uncacheable marker Statamic reads', function (string $marker): void {
    expect(pageCacheModeRequest('/engineering', headers: [$marker => 'true'])->headers->get(ReportPageCacheMode::HEADER))
        ->toBe('bypassed');
})->with(['X-Statamic-Draft', 'X-Statamic-Private', 'X-Statamic-Protected', 'X-Statamic-Uncacheable']);

it('reports bypassed for a request Statamic does not store', function (string $method): void {
    expect(pageCacheModeRequest('/transporter-room', $method)->headers->get(ReportPageCacheMode::HEADER))
        ->toBe('bypassed');
})->with(['POST', 'HEAD']);

it('reports bypassed for a GET that is not stored, such as an error page', function (): void {
    $request = Request::create('http://localhost/brig');

    $response = app(ReportPageCacheMode::class)->handle(
        $request,
        fn (Request $inner): SymfonyResponse => app(StaticCacheMiddleware::class)->handle(
            $inner,
            fn (): Response => new Response('<p>Lieutenant Sulu</p>', 500),
        ),
    );

    expect($response->headers->get(ReportPageCacheMode::HEADER))->toBe('bypassed');
});

it('wraps the page cache middleware in the front-end group', function (): void {
    $group = array_values(mustBeArray(app('router')->getMiddlewareGroups()['statamic.web'] ?? null, 'the statamic.web middleware group'));

    $reporter = array_search(ReportPageCacheMode::class, $group, true);
    $cache = array_search(StaticCacheMiddleware::class, $group, true);
    if (! \is_int($reporter) || ! \is_int($cache)) {
        throw new RuntimeException('statamic.web must hold both the page cache mode reporter and the page cache middleware.');
    }

    expect($reporter)->toBeLessThan($cache);
});

it('reports on for a 404 the application cacher keeps', function (): void {
    $request = Request::create('http://localhost/romulan-neutral-zone');

    $response = app(ReportPageCacheMode::class)->handle(
        $request,
        fn (Request $inner): SymfonyResponse => app(StaticCacheMiddleware::class)->handle(
            $inner,
            fn (): Response => new Response('<p>Not found, Mr. Spock</p>', 404),
        ),
    );

    expect($response->headers->get(ReportPageCacheMode::HEADER))->toBe('on');
});

it('reports bypassed for an excluded URL', function (): void {
    config(['statamic.static_caching.exclude.urls' => ['/engine-room']]);

    expect(pageCacheModeRequest('/engine-room')->headers->get(ReportPageCacheMode::HEADER))->toBe('bypassed')
        ->and(app(Cacher::class)->hasCachedPage(Request::create('http://localhost/engine-room')))->toBeFalse();
});

/**
 * The mode reported for a page the next middleware returns as given, with no page cache middleware in between.
 */
function pageCacheModeOf(SymfonyResponse $page, ?Request $request = null): ?string
{
    $request ??= Request::create('http://localhost/bridge');
    app()->instance('request', $request);

    return app(ReportPageCacheMode::class)->handle($request, fn (): SymfonyResponse => $page)->headers->get(ReportPageCacheMode::HEADER);
}

it('reports on for a page served from the cache, even for a request Statamic would not store', function (): void {
    $served = new Response('<p>Mr. Scott</p>');
    $served->setStaticCacheResponseStatus(ResponseStatus::HIT);

    expect(pageCacheModeOf($served, Request::create('http://localhost/bridge', 'POST')))->toBe('on');
});

it('reads a response that is not a Laravel response', function (): void {
    expect(pageCacheModeOf(new SymfonyResponse('<p>Lieutenant Uhura</p>')))->toBe('on');
});

it('keeps only a 200 under a cacher other than the application cacher', function (int $status, string $mode): void {
    $this->app->instance(Cacher::class, new NullCacher);

    expect(pageCacheModeOf(new Response('<p>Ensign Chekov</p>', $status)))->toBe($mode);
})->with([
    'a 200 is stored' => [200, 'on'],
    'a 404 is not' => [404, 'bypassed'],
]);

it('stores a page only when it has a body', function (string $body, string $mode): void {
    // A streamed response's content reads false
    $page = $body === 'streamed' ? new StreamedResponse(static function (): void {}) : new Response($body);

    expect(pageCacheModeOf($page))->toBe($mode);
})->with([
    'an empty body' => ['', 'bypassed'],
    'a body of 0' => ['0', 'on'],
    'a streamed body' => ['streamed', 'bypassed'],
]);

it('reports bypassed for a preview, which renders unpublished changes', function (): void {
    $token = Token::make('spock'.bin2hex(random_bytes(8)), FrontendController::class);
    $token->save();

    try {
        $preview = Request::create('http://localhost/bridge', 'GET', ['token' => $token->token()]);

        expect(pageCacheModeOf(new Response('<p>Mr. Spock</p>'), $preview))->toBe('bypassed')
            ->and(pageCacheModeOf(new Response('<p>Mr. Spock</p>')))->toBe('on');
    } finally {
        $token->delete();
    }
});
