<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ShareHomepageCache;
use App\Services\SharedHomepageRender;
use App\StaticCaching\SlashlessApplicationCacher;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Site;
use Statamic\Facades\StaticCache;
use Statamic\Facades\Token;
use Statamic\Http\Controllers\FrontendController;
use Statamic\Sites\Site as SiteModel;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\Cachers\FileCacher;
use Statamic\StaticCaching\Cachers\NullCacher;
use Statamic\StaticCaching\DefaultUrlExcluder;
use Statamic\StaticCaching\Middleware\Cache as StaticCacheMiddleware;
use Statamic\StaticCaching\NoCache\Session;
use Statamic\StaticCaching\Replacers\CsrfTokenReplacer;
use Statamic\StaticCaching\Replacers\NoCacheReplacer;
use Statamic\StaticCaching\UrlExcluder;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Http\Middleware\MarkIncompleteSchemaUncacheable;
use UAMSWeb\Aether\Schema\Listeners\InvalidateSchemaJsonLdCache;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;

// cspell:ignore Cachers (Statamic's cache implementation namespace).

uses(TestCase::class);

covers(ShareHomepageCache::class, SharedHomepageRender::class);

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'statamic.static_caching.strategy' => 'half',
    ]);

    $this->app->instance(Cacher::class, new SlashlessApplicationCacher(
        Cache::store(),
        ['base_url' => 'http://localhost'],
    ));
});

/**
 * @param  Closure(Request): SymfonyResponse  $render
 * @param  array<string, string>  $server
 * @param  array<string, string>  $cookies
 */
function homepageCacheRequest(
    Closure $render,
    ?GenericUser $visitor = null,
    string $path = '/',
    array $server = [],
    string $method = 'GET',
    array $cookies = [],
): SymfonyResponse {
    $request = Request::create('http://localhost'.$path, $method, cookies: $cookies, server: $server);
    app()->instance('request', $request);
    $request->setUserResolver(fn (): ?GenericUser => $visitor);

    $response = app(StaticCacheMiddleware::class)->handle(
        $request,
        fn (Request $inner): SymfonyResponse => app(MarkIncompleteSchemaUncacheable::class)->handle($inner, $render),
    );
    event(new ResponsePrepared($request, $response));

    return $response;
}

/**
 * @return Closure(): Response
 */
function pendingHomepageRender(int &$count): Closure
{
    $schema = app(SchemaJsonLdOutputCache::class);
    $key = 'schema_templates:json_ld:v'.$schema->currentBust().':default:en:home:aa:bb';
    Cache::forever($schema->lastGoodKey($key), 'Previous metadata');

    return function () use ($schema, $key, &$count): Response {
        $count++;

        return new Response('<h1>Build '.$count.'</h1>'.$schema->remember($key, 60, fn (): string => 'Updated metadata'));
    };
}

it('resolves the homepage behavior from the usual Statamic cache middleware', function (): void {
    expect(app()->bound(StaticCacheMiddleware::class))->toBeTrue();
});

it('shares only the latest publish and fills the half cache when its metadata is ready', function (): void {
    $schema = app(SchemaJsonLdOutputCache::class);
    $cacher = app(Cacher::class);
    $counter = 0;
    $heading = 'Original';
    $cached = Request::create('http://localhost/');
    $coldScript = '<script type="application/ld+json">{"name":"Original"}</script>';

    $key = fn (): string => 'schema_templates:json_ld:v'.$schema->currentBust().':default:en:home:aa:bb';
    Cache::forever($key(), $coldScript);
    Cache::forever($schema->lastGoodKey($key()), $coldScript);

    $render = function () use ($schema, $key, &$heading, &$counter): Response {
        $version = $heading;
        $counter++;
        $metadata = $schema->remember(
            $key(),
            60,
            fn (): string => '<script type="application/ld+json">{"name":"'.$version.'"}</script>',
        );

        $nonce = app(SecurityHeaders::NONCE_KEY);
        if (! \is_string($nonce)) {
            throw new RuntimeException('Expected a request nonce in the homepage fixture.');
        }

        return new Response('<h1>'.$version.'</h1><style nonce="'.$nonce.'"></style>'.$metadata);
    };

    app()->instance(SecurityHeaders::NONCE_KEY, 'original-nonce');
    expect(homepageCacheRequest($render)->getContent())->toContain('<h1>Original</h1>')
        ->and($cacher->hasCachedPage($cached))->toBeTrue();

    config(['schema_templates.json_ld_cache.invalidate_entry_collections' => ['pages']]);
    $collection = new Collection;
    $collection->handle('pages');

    $entry = new Entry;
    $entry->id('home');
    $entry->collection($collection);

    $heading = 'First publish';
    app(InvalidateSchemaJsonLdCache::class)->handle(new EntrySaved($entry));
    $cacher->invalidateUrl('http://localhost/');
    app()->instance(SecurityHeaders::NONCE_KEY, 'first-publish-nonce');
    expect(homepageCacheRequest($render)->getContent())->toContain('<h1>First publish</h1>')
        ->and($cacher->hasCachedPage($cached))->toBeFalse();

    $heading = 'Second publish';
    app(InvalidateSchemaJsonLdCache::class)->handle(new EntrySaved($entry));
    $cacher->invalidateUrl('http://localhost/');
    for ($guest = 1; $guest <= 5; $guest++) {
        $nonce = 'second-publish-guest-'.$guest;
        app()->instance(SecurityHeaders::NONCE_KEY, $nonce);
        $response = homepageCacheRequest($render);

        expect($response->getContent())->toContain('<h1>Second publish</h1>', 'nonce="'.$nonce.'"', $coldScript)
            ->not->toContain('<h1>First publish</h1>')
            ->and($response->headers->get('X-Statamic-Uncacheable'))->toBe('true')
            ->and($cacher->hasCachedPage($cached))->toBeFalse();
    }
    expect($counter)->toBe(3);

    app(DeferredCallbackCollection::class)->invoke();
    expect(homepageCacheRequest($render)->getContent())->toContain('{"name":"Second publish"}')
        ->and($cacher->hasCachedPage($cached))->toBeTrue()
        ->and(homepageCacheRequest($render)->getContent())->toContain('<h1>Second publish</h1>')
        ->and($counter)->toBe(4);
});

it('gives a signed-in visitor a fresh page before and after the guest cache fills', function (string $path): void {
    $visitor = new GenericUser(['id' => 123, 'name' => 'Signed-in member']);
    $request = Request::create('http://localhost'.$path);
    $cacher = app(Cacher::class);
    $count = 0;
    $render = function (Request $request) use (&$count): Response {
        $count++;

        return new Response($request->user() === null ? '<a>Log in</a>' : '<span>Signed-in member</span><a>Log out</a>');
    };

    $first = homepageCacheRequest($render, $visitor, $path);
    expect($first->getContent())->toContain('Signed-in member', 'Log out')
        ->and($first->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($first->headers->get('X-Statamic-Uncacheable'))->toBe('true')
        ->and($cacher->hasCachedPage($request))->toBeFalse();

    expect(homepageCacheRequest($render, path: $path)->getContent())->toContain('Log in')
        ->and($cacher->hasCachedPage($request))->toBeTrue();

    $after = homepageCacheRequest($render, $visitor, $path);
    expect($after->getContent())->toContain('Signed-in member', 'Log out')
        ->and($after->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($after->headers->get('X-Statamic-Uncacheable'))->toBe('true')
        ->and(homepageCacheRequest($render, path: $path)->getContent())->toContain('Log in')->not->toContain('Signed-in member')
        ->and($count)->toBe(3);
})->with(['/', '/about', '/about/vision-mission-core-values', '/people/cam-patterson', '/news/story', '/news/story/', '/news?page=2']);

it('never stores a signed-in page with the file cache', function (): void {
    $cacher = Mockery::mock(FileCacher::class)->shouldIgnoreMissing();
    $cacher->shouldNotReceive('cachePage');
    $cacher->shouldNotReceive('getCachedPage');

    app()->instance(Cacher::class, $cacher);

    $response = homepageCacheRequest(fn (): Response => new Response('Member'), new GenericUser(['id' => 123]), '/news/story');

    expect($response->getContent())->toBe('Member')
        ->and($response->headers->get('X-Statamic-Uncacheable'))->toBe('true');
});

it('leaves a signed-in page alone when static caching is off', function (): void {
    app()->instance(Cacher::class, new NullCacher);

    $response = homepageCacheRequest(fn (): Response => new Response('Member'), new GenericUser(['id' => 123]), '/news/story');

    expect($response->getContent())->toBe('Member')
        ->and($response->headers->has('X-Statamic-Uncacheable'))->toBeFalse()
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeFalse();
});

it('leaves cookie-bearing and query-string guests on their own render paths while metadata is pending', function (string $path): void {
    $count = 0;
    $render = pendingHomepageRender($count);

    expect(homepageCacheRequest($render, path: $path)->getContent())->toContain('Build 1')
        ->and(homepageCacheRequest($render, path: $path, server: ['HTTP_COOKIE' => 'visitor=1'])->getContent())->toContain('Build 2')
        ->and(homepageCacheRequest($render, path: $path.'?campaign=1')->getContent())->toContain('Build 3')
        ->and(homepageCacheRequest($render, path: $path, cookies: ['visitor' => '1'])->getContent())->toContain('Build 4')
        ->and(homepageCacheRequest($render, path: $path)->getContent())->toContain('Build 1')
        ->and($count)->toBe(4);
})->with(['/', '/about', '/about/vision-mission-core-values', '/people/cam-patterson']);

it('keeps signed-in HEAD requests private even with a cached guest page', function (): void {
    $guest = homepageCacheRequest(fn (): Response => new Response('Guest page'), path: '/about');
    expect($guest->getContent())->toBe('Guest page')
        ->and(app(Cacher::class)->hasCachedPage(Request::create('http://localhost/about')))->toBeTrue();

    $member = homepageCacheRequest(
        fn (): Response => new Response('', 200, ['X-Page' => 'Member']),
        new GenericUser(['id' => 123]),
        '/about',
        method: 'HEAD',
    );

    expect($member->headers->get('X-Page'))->toBe('Member')
        ->and($member->headers->get('X-Statamic-Uncacheable'))->toBe('true')
        ->and($member->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

it('fills in the current form token for members and skips invalid replacers', function (): void {
    config(['statamic.static_caching.replacers' => [
        'missing-replacer',
        NoCacheReplacer::class,
        CsrfTokenReplacer::class,
    ]]);
    app()->instance(NoCacheReplacer::class, new stdClass);
    session()->regenerateToken();
    $token = csrf_token();

    $response = homepageCacheRequest(
        fn (): Response => new Response('<input value="'.CsrfTokenReplacer::REPLACEMENT.'">'),
        new GenericUser(['id' => 123]),
        '/about',
    );

    expect($token)->not->toBeEmpty()
        ->and($response->getContent())->toBe('<input value="'.$token.'">');
});

it('passes redirects through without treating them as shareable HTML', function (bool $signedIn): void {
    $redirect = new RedirectResponse('/elsewhere');
    $result = homepageCacheRequest(
        fn (): RedirectResponse => $redirect,
        $signedIn ? new GenericUser(['id' => 123]) : null,
        '/about',
    );

    expect($result)->toBe($redirect)
        ->and($result->headers->get('Location'))->toBe('/elsewhere')
        ->and(app(Cacher::class)->hasCachedPage(Request::create('http://localhost/about')))->toBeFalse();
})->with(['guest' => false, 'member' => true]);

it('reserves a pending guest page for ordinary GET requests', function (): void {
    $count = 0;
    $render = pendingHomepageRender($count);

    expect(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 1');
    foreach (['HEAD', 'POST'] as $method) {
        homepageCacheRequest($render, path: '/about', method: $method);
    }
    expect($count)->toBe(3);
    foreach ([
        ['HTTP_AUTHORIZATION' => 'Bearer test'],
        ['HTTP_RANGE' => 'bytes=0-10'],
        ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        ['HTTP_ACCEPT' => 'application/json'],
    ] as $headers) {
        $response = homepageCacheRequest($render, path: '/about', server: $headers);
        expect($response->getContent())->not->toContain('Build 1');
    }
    expect($count)->toBe(7)
        ->and(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 1');
});

it('gives a preview its own render, even with a reserved guest page', function (): void {
    $count = 0;
    $render = pendingHomepageRender($count);
    $token = Token::make('uhura'.bin2hex(random_bytes(8)), FrontendController::class);
    $token->save();

    try {
        expect(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 1');

        // A preview renders unsaved changes, so it never takes the shared guest copy
        $preview = homepageCacheRequest($render, path: '/about', server: ['HTTP_X_STATAMIC_TOKEN' => $token->token()]);

        expect($preview->getContent())->toContain('Build 2')
            ->and(homepageCacheRequest($render, path: '/about', server: ['HTTP_X_STATAMIC_TOKEN' => 'no-such-token'])->getContent())->toContain('Build 1');
    } finally {
        $token->delete();
    }
});

it('honors cache exclusions even after the shortcut has a guest copy', function (): void {
    $count = 0;
    $render = pendingHomepageRender($count);
    expect(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 1')
        ->and(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 1');

    app()->instance(UrlExcluder::class, new DefaultUrlExcluder('http://localhost', ['/about']));
    expect(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 2')
        ->and(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 3');
});

it('does not reuse guest copies when static caching is disabled', function (): void {
    $count = 0;
    $render = pendingHomepageRender($count);
    expect(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 1');

    app()->instance(Cacher::class, new NullCacher);
    expect(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 2');
});

it('keeps pages with visitor-specific regions out of the shortcut', function (): void {
    $count = 0;
    $render = pendingHomepageRender($count);
    app(Session::class)->pushRegion('Member links', [], 'antlers.html');

    expect(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 1')
        ->and(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 2');
});

it('does not share the default page across sites or without a known site', function (string $site): void {
    $count = 0;
    $render = pendingHomepageRender($count);
    expect(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 1')
        ->and(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 1');

    $default = Site::default();
    $current = $site === 'other' ? Site::get('health') : $default;
    if (! $current instanceof SiteModel) {
        throw new RuntimeException('Expected an active site before simulating missing site information.');
    }
    expect($current->handle())->toBe($site === 'other' ? 'health' : 'default');
    Site::shouldReceive('current')->andReturn($site === 'missing current' ? null : $current);
    Site::shouldReceive('default')->andReturn($site === 'missing default' ? null : $default);

    expect(homepageCacheRequest($render, path: '/about')->getContent())->toContain('Build 2');
})->with(['other', 'missing current', 'missing default']);

it('rejects a cache lock that returns no response', function (): void {
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()->andReturnNull();
    StaticCache::shouldReceive('cacheStore->lock')->once()->andReturn($lock);

    homepageCacheRequest(fn (): Response => new Response('Expected page'), path: '/about', method: 'POST');
})->throws(UnexpectedValueException::class, 'The Statamic cache did not return an HTTP response.');

it('drops both Health home addresses on save and keeps unrelated copies', function (): void {
    $cache = app(Cacher::class);
    config(['app.url' => 'http://localhost']);
    $paths = ['/health', '/health/', '/health/?view=1', '/health/provider', '/giving/'];
    foreach ($paths as $path) {
        homepageCacheRequest(fn (): Response => new Response('Original'), path: $path);
        expect($cache->hasCachedPage(Request::create('http://localhost'.$path)))->toBeTrue();
    }

    $cache->invalidateUrls(['http://localhost/about', 'http://localhost/health/provider/health']);
    expect($cache->hasCachedPage(Request::create('http://localhost/health/')))->toBeTrue();

    $cache->invalidateUrls(['http://localhost/health']);
    expect($cache->hasCachedPage(Request::create('http://localhost/health')))->toBeFalse()
        ->and($cache->hasCachedPage(Request::create('http://localhost/health/')))->toBeFalse()
        ->and($cache->hasCachedPage(Request::create('http://localhost/health/?view=1')))->toBeFalse()
        ->and($cache->hasCachedPage(Request::create('http://localhost/health/provider')))->toBeTrue()
        ->and($cache->hasCachedPage(Request::create('http://localhost/giving/')))->toBeTrue();
});

it('shares only pending copies of the three public pages and keeps each address separate', function (): void {
    $schema = app(SchemaJsonLdOutputCache::class);
    $key = 'schema_templates:json_ld:v'.$schema->currentBust().':default:en:pending:aa:bb';
    Cache::forever($schema->lastGoodKey($key), 'Previous metadata');
    $counter = 0;
    $render = function (Request $request) use ($schema, $key, &$counter): Response {
        $counter++;

        return new Response($request->getPathInfo().' build '.$counter.' '.$schema->remember($key, 60, fn (): string => 'New metadata'));
    };

    $pages = ['/about', '/about/vision-mission-core-values', '/people/cam-patterson'];
    foreach ($pages as $index => $path) {
        $first = homepageCacheRequest($render, path: $path);
        expect($first->getContent())->toContain($path.' build '.($index + 1))
            ->and($first->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    }

    foreach ($pages as $index => $path) {
        expect(homepageCacheRequest($render, path: $path)->getContent())->toContain($path.' build '.($index + 1));
    }

    expect($counter)->toBe(3);
    // The slashed address internal links use shares the copy of the unslashed one.
    expect(homepageCacheRequest($render, path: '/about/')->getContent())->toContain('/about build 1')
        ->and($counter)->toBe(3);

    foreach (['/about/team', '/people/other', '/health/'] as $outside) {
        $first = homepageCacheRequest($render, path: $outside);
        expect(homepageCacheRequest($render, path: $outside)->getContent())->not->toBe($first->getContent());
    }

    app(DeferredCallbackCollection::class)->invoke();
    foreach ($pages as $path) {
        expect(homepageCacheRequest($render, path: $path)->getContent())->toContain('New metadata')
            ->and(app(Cacher::class)->hasCachedPage(Request::create('http://localhost'.$path)))->toBeTrue();
    }
});

it('shares a page asked for with the slash its links carry', function (): void {
    $shared = new ReflectionMethod(ShareHomepageCache::class, 'isSharedPage');
    $middleware = app(ShareHomepageCache::class);

    expect($shared->invoke($middleware, Request::create('http://localhost/about/')))->toBeTrue()
        ->and($shared->invoke($middleware, Request::create('http://localhost/about')))->toBeTrue()
        ->and($shared->invoke($middleware, Request::create('http://localhost/about/more/')))->toBeFalse();
});
