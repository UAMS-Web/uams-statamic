<?php

declare(strict_types=1);

use App\Providers\StaticCachingServiceProvider;
use App\StaticCaching\SlashlessApplicationCacher;
use App\Support\TrailingSlash;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\ResponsePrepared;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\StaticCacheManager;
use Tests\TestCase;

uses(TestCase::class);

covers(SlashlessApplicationCacher::class, StaticCachingServiceProvider::class);

function slashlessCacher(): SlashlessApplicationCacher
{
    config(['statamic.static_caching.strategy' => 'half']);

    $cacher = app(StaticCacheManager::class)->driver('half');

    if (! $cacher instanceof SlashlessApplicationCacher) {
        throw new RuntimeException('The application cacher is not the slashless one.');
    }

    $cacher->flush();

    return $cacher;
}

it('names a cached page without the trailing slash', function (string $requested, string $named): void {
    expect(slashlessCacher()->getUrl(Request::create($requested)))->toBe($named);
})->with([
    'a page' => ['http://localhost/about/', 'http://localhost/about'],
    'with a query' => ['http://localhost/news/?page=2', 'http://localhost/news?page=2'],
    'without a slash' => ['http://localhost/about', 'http://localhost/about'],
    'the home page' => ['http://localhost/', 'http://localhost/'],
]);

it('names it that way from the first time the site asks for a cacher', function (): void {
    config(['statamic.static_caching.strategy' => 'half']);
    // Another provider asks while the site boots, before this site's own providers do
    app()->forgetInstance(StaticCacheManager::class);

    expect(app(Cacher::class)->getUrl(Request::create('http://localhost/about/')))->toBe('http://localhost/about');
});

it('clears a page that was asked for with a slash', function (string $cleared, bool $batch): void {
    $cacher = slashlessCacher();
    $visit = Request::create('http://localhost/about/');
    $cacher->cachePage($visit, '<h1>About</h1>');
    event(new ResponsePrepared($visit, new Response('<h1>About</h1>')));
    expect($cacher->hasCachedPage($visit))->toBeTrue();

    $batch ? $cacher->invalidateUrls([$cleared]) : $cacher->invalidateUrl($cleared);

    expect($cacher->hasCachedPage($visit))->toBeFalse();
})->with([
    'by the address an entry stores' => ['http://localhost/about', false],
    'by the address as it was requested' => ['http://localhost/about/', false],
    'in a batch, by the stored address' => ['http://localhost/about', true],
    'in a batch, by the requested address' => ['http://localhost/about/', true],
]);

it('clears the home page by its own address', function (bool $batch): void {
    $cacher = slashlessCacher();
    $visit = Request::create('http://localhost/');
    $cacher->cachePage($visit, '<h1>Home</h1>');
    event(new ResponsePrepared($visit, new Response('<h1>Home</h1>')));
    expect($cacher->hasCachedPage($visit))->toBeTrue();

    $batch ? $cacher->invalidateUrls(['http://localhost/']) : $cacher->invalidateUrl('/', 'http://localhost');

    expect($cacher->hasCachedPage($visit))->toBeFalse();
})->with(['alone' => false, 'in a batch' => true]);

it('clears only the query string that was named', function (): void {
    $cacher = slashlessCacher();
    [$second, $third] = array_map(static function (int $page) use ($cacher): Request {
        $visit = Request::create("http://localhost/news/?page={$page}");
        $cacher->cachePage($visit, "<h1>Page {$page}</h1>");
        event(new ResponsePrepared($visit, new Response("<h1>Page {$page}</h1>")));
        expect($cacher->hasCachedPage($visit))->toBeTrue();

        return $visit;
    }, [2, 3]);

    $cacher->invalidateUrl('http://localhost/news/?page=2');

    expect($cacher->hasCachedPage($second))->toBeFalse()
        ->and($cacher->hasCachedPage($third))->toBeTrue();
});

it("keeps a breadcrumb's identifier with its address", function (): void {
    expect(TrailingSlash::page('<a href="/about" itemid="/about">About</a>'))
        ->toBe('<a href="/about/" itemid="/about/">About</a>')
        ->and(TrailingSlash::page('<a href="/about" itemid="/about#id">About</a>'))
        ->toBe('<a href="/about/" itemid="/about#id">About</a>');
});
