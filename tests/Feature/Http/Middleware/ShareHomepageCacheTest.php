<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ShareHomepageCache;
use App\Services\SharedHomepageRender;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaved;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\Cachers\ApplicationCacher;
use Statamic\StaticCaching\Middleware\Cache as StaticCacheMiddleware;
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

    $this->app->instance(Cacher::class, new ApplicationCacher(
        Cache::store(),
        ['base_url' => 'http://localhost'],
    ));
});

/**
 * @param  Closure(Request): Response  $render
 * @param  array<string, string>  $server
 */
function homepageCacheRequest(
    Closure $render,
    ?GenericUser $visitor = null,
    string $path = '/',
    array $server = [],
): SymfonyResponse {
    $request = Request::create('http://localhost'.$path, server: $server);
    app()->instance('request', $request);
    $request->setUserResolver(fn (): ?GenericUser => $visitor);

    $response = app(StaticCacheMiddleware::class)->handle(
        $request,
        fn (Request $inner): SymfonyResponse => app(MarkIncompleteSchemaUncacheable::class)->handle($inner, $render),
    );
    event(new ResponsePrepared($request, $response));

    return $response;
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
        ->and($cacher->hasCachedPage($request))->toBeFalse();

    expect(homepageCacheRequest($render, path: $path)->getContent())->toContain('Log in')
        ->and($cacher->hasCachedPage($request))->toBeTrue();

    $after = homepageCacheRequest($render, $visitor, $path);
    expect($after->getContent())->toContain('Signed-in member', 'Log out')
        ->and($after->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and(homepageCacheRequest($render, path: $path)->getContent())->toContain('Log in')->not->toContain('Signed-in member')
        ->and($count)->toBe(3);
})->with(['/', '/about', '/about/vision-mission-core-values', '/people/cam-patterson']);

it('leaves cookie-bearing and query-string guests on their own render paths while metadata is pending', function (string $path): void {
    $schema = app(SchemaJsonLdOutputCache::class);
    $key = 'schema_templates:json_ld:v'.$schema->currentBust().':default:en:home:aa:bb';
    Cache::forever($schema->lastGoodKey($key), 'Previous metadata');
    $count = 0;

    $render = function () use ($schema, $key, &$count): Response {
        $count++;

        return new Response('<h1>Build '.$count.'</h1>'.$schema->remember($key, 60, fn (): string => 'Updated metadata'));
    };

    expect(homepageCacheRequest($render, path: $path)->getContent())->toContain('Build 1')
        ->and(homepageCacheRequest($render, path: $path, server: ['HTTP_COOKIE' => 'visitor=1'])->getContent())->toContain('Build 2')
        ->and(homepageCacheRequest($render, path: $path.'?campaign=1')->getContent())->toContain('Build 3')
        ->and(homepageCacheRequest($render, path: $path)->getContent())->toContain('Build 1')
        ->and($count)->toBe(3);
})->with(['/', '/about', '/about/vision-mission-core-values', '/people/cam-patterson']);

it('drops both Health home addresses on save and keeps unrelated copies', function (): void {
    $cache = app(Cacher::class);
    config(['app.url' => 'http://localhost']);
    $paths = ['/health', '/health/', '/health/?view=1', '/health/providers', '/about/'];
    foreach ($paths as $path) {
        homepageCacheRequest(fn (): Response => new Response('Original'), path: $path);
        expect($cache->hasCachedPage(Request::create('http://localhost'.$path)))->toBeTrue();
    }

    $cache->invalidateUrls(['http://localhost/about', 'http://localhost/health/providers/health']);
    expect($cache->hasCachedPage(Request::create('http://localhost/health/')))->toBeTrue();

    $cache->invalidateUrls(['http://localhost/health']);
    expect($cache->hasCachedPage(Request::create('http://localhost/health')))->toBeFalse()
        ->and($cache->hasCachedPage(Request::create('http://localhost/health/')))->toBeFalse()
        ->and($cache->hasCachedPage(Request::create('http://localhost/health/?view=1')))->toBeFalse()
        ->and($cache->hasCachedPage(Request::create('http://localhost/health/providers')))->toBeTrue()
        ->and($cache->hasCachedPage(Request::create('http://localhost/about/')))->toBeTrue();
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
    foreach (['/about/team', '/about/', '/people/other', '/health/'] as $outside) {
        $first = homepageCacheRequest($render, path: $outside);
        expect(homepageCacheRequest($render, path: $outside)->getContent())->not->toBe($first->getContent());
    }

    app(DeferredCallbackCollection::class)->invoke();
    foreach ($pages as $path) {
        expect(homepageCacheRequest($render, path: $path)->getContent())->toContain('New metadata')
            ->and(app(Cacher::class)->hasCachedPage(Request::create('http://localhost'.$path)))->toBeTrue();
    }
});
