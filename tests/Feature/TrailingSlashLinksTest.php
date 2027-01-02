<?php

declare(strict_types=1);

use App\Http\Middleware\PrintTrailingSlashes;
use App\StaticCaching\TrailingSlashReplacer;
use App\Support\TrailingSlash;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Statamic\Facades\Antlers;
use Statamic\Facades\URL;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Internal addresses are printed with a trailing slash, as WordPress prints
 * them (UAMS-Web/uams-statamic#2861).
 *
 * @command  php artisan test --compact tests/Feature/TrailingSlashLinksTest.php
 */
uses(TestCase::class);

covers(PrintTrailingSlashes::class, TrailingSlashReplacer::class, TrailingSlash::class);

it('serves both forms of an address and names the slash form canonical', function (): void {
    /** @var TestCase $test */
    $test = $this->withoutVite();

    foreach (['/health', '/health/'] as $path) {
        $html = (string) $test->get($path)->assertOk()->getContent();

        Assert::assertSame(1, preg_match('/<link rel="canonical" href="([^"]+)"/', $html, $matches), $path);
        Assert::assertStringEndsWith('/health/', $matches[1] ?? '', $path);
    }
});

it('prints page links with a trailing slash and leaves files and other sites alone', function (): void {
    /** @var TestCase $test */
    $test = $this->withoutVite();

    $html = (string) $test->get('/health/')->assertOk()->getContent();

    preg_match_all('/<a\s[^>]*href="(\/health[^"]*)"/', $html, $matches);
    Assert::assertNotEmpty($matches[1]);

    // Includes the addresses add-ons join by hand, such as the search page's
    Assert::assertContains('/health/search/', $matches[1]);

    foreach ($matches[1] as $href) {
        $path = (string) parse_url($href, PHP_URL_PATH);

        if (pathinfo($path, PATHINFO_EXTENSION) === '') {
            Assert::assertStringEndsWith('/', $path, $href);
        } else {
            Assert::assertStringEndsNotWith('/', $path, $href);
        }
    }
});

it('lists addresses with a trailing slash in the sitemap', function (): void {
    /** @var TestCase $test */
    $test = $this->withoutVite();

    $map = (string) $test->get('/health/sitemap.xml')->assertOk()->streamedContent();
    preg_match_all('/<loc>([^<]+)<\/loc>/', $map, $locations);
    Assert::assertNotEmpty($locations[1]);

    foreach ($locations[1] as $location) {
        Assert::assertStringEndsWith('/', $location);
    }
});

it('leaves lookups by the current address working while a page is built', function (): void {
    $lookup = fn (): string => (string) Antlers::parse('{{ children of="/about" collection="pages" }}[{{ url }}]{{ /children }}', [], true);
    $expected = $lookup();
    Assert::assertStringContainsString('[/about/', $expected);

    // A probe route ahead of Statamic's catch-all, so the lookup runs inside a page request
    $probe = Route::get('/__coverage/children', fn (): string => (URL::isEnforcingTrailingSlashes() ? 'enforcing ' : '').$lookup())
        ->middleware('web');
    $routes = new RouteCollection;
    $routes->add($probe);

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if ($route !== $probe) {
            $routes->add($route);
        }
    }

    app('router')->setRoutes($routes);

    /** @var TestCase $test */
    $test = $this;

    // Served as text/html, so the probe's output is a page with no links to rewrite
    Assert::assertSame($expected, $test->get('/__coverage/children/')->assertOk()->getContent());
});

it('adds the slash to page addresses only', function (string $address, string $expected): void {
    Assert::assertSame($expected, TrailingSlash::address($address));
})->with([
    'a page' => ['/about', '/about/'],
    'a page that has it' => ['/about/', '/about/'],
    'the home page' => ['/', '/'],
    'a query string' => ['/about?page=2', '/about/?page=2'],
    'an anchor' => ['/about#list', '/about/#list'],
    'an anchor alone' => ['#list', '#list'],
    'a query string alone' => ['?page=2', '?page=2'],
    'a relative address' => ['about', 'about'],
    'a file' => ['/files/map.pdf', '/files/map.pdf'],
    'a form action' => ['/!/forms/contact', '/!/forms/contact'],
    'the control panel' => ['/cp/collections', '/cp/collections'],
    'another site' => ['https://example.org/somewhere', 'https://example.org/somewhere'],
    'another site with no scheme' => ['//example.org/somewhere', '//example.org/somewhere'],
    'an email address' => ['mailto:someone@example.org', 'mailto:someone@example.org'],
]);

it('rewrites the addresses a page prints and nothing else', function (): void {
    $page = '<link rel="canonical" href="/about"><link rel="stylesheet" href="/build/app">'
        .'<meta property="og:url" content="/about"><a data-note="a > b" data-href="/x" href=\'/about\'>about</a>'
        .'<img src="/img"><form action="/search"></form>';

    Assert::assertSame(
        '<link rel="canonical" href="/about/"><link rel="stylesheet" href="/build/app">'
        .'<meta property="og:url" content="/about/"><a data-note="a > b" data-href="/x" href=\'/about/\'>about</a>'
        .'<img src="/img"><form action="/search"></form>',
        TrailingSlash::page($page),
    );
});

it('stores a statically cached page with the slashes', function (): void {
    $response = new Response('<a href="/about">about</a>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);

    (new TrailingSlashReplacer)->prepareResponseToCache($response, $response);

    Assert::assertSame('<a href="/about/">about</a>', $response->getContent());
    Assert::assertContains(TrailingSlashReplacer::class, config()->array('statamic.static_caching.replacers'));
});

it('stores a cached response without a type as a page, and leaves another type alone', function (?string $type, string $expected): void {
    $response = new Response('<a href="/about">about</a>', 200, $type === null ? [] : ['Content-Type' => $type]);

    (new TrailingSlashReplacer)->prepareResponseToCache($response, $response);

    Assert::assertSame($expected, $response->getContent());
})->with([
    'no type' => [null, '<a href="/about/">about</a>'],
    'JSON' => ['application/json', '<a href="/about">about</a>'],
]);

it('leaves a response that is not a page as it was built', function (BaseResponse $response): void {
    $sent = (new PrintTrailingSlashes)->handle(Request::create('/old'), fn (): BaseResponse => $response);

    Assert::assertSame($response, $sent);
    Assert::assertSame('<a href="/about">about</a>', $response instanceof StreamedResponse
        ? TestResponse::fromBaseResponse($response)->streamedContent()
        : $response->getContent());
})->with([
    'no type' => fn (): BaseResponse => new Response('<a href="/about">about</a>'),
    'JSON' => fn (): BaseResponse => new Response('<a href="/about">about</a>', 200, ['Content-Type' => 'application/json']),
    'a stream' => fn (): BaseResponse => new StreamedResponse(static function (): void {
        echo '<a href="/about">about</a>';
    }, 200, ['Content-Type' => 'text/html']),
]);

it('puts the slash setting back once the sitemap is answered', function (bool $before): void {
    URL::enforceTrailingSlashes($before);

    try {
        $response = (new PrintTrailingSlashes)->handle(
            Request::create('/health/sitemap.xml'),
            fn (): BaseResponse => new Response(URL::isEnforcingTrailingSlashes() ? 'on' : 'off'),
        );

        Assert::assertSame('on', $response->getContent());
        Assert::assertSame($before, URL::isEnforcingTrailingSlashes());
    } finally {
        URL::enforceTrailingSlashes(false);
    }
})->with(['off before' => false, 'on before' => true]);

it('sends a redirect to the slash form and leaves files and other sites alone', function (string $to, string $expected): void {
    $response = (new PrintTrailingSlashes)->handle(Request::create('/old'), fn (): RedirectResponse => redirect()->to($to));

    $location = (string) $response->headers->get('Location');

    Assert::assertTrue(str_ends_with($location, $expected), $location);
})->with([
    'a page' => ['/health/location', '/health/location/'],
    'a query string and an anchor' => ['/health/location?page=2#list', '/health/location/?page=2#list'],
    'a file' => ['/health/sitemap.xml', '/health/sitemap.xml'],
    'another site' => ['https://example.org/somewhere', 'https://example.org/somewhere'],
]);

it('leaves the web server rule that stripped the slash out', function (): void {
    Assert::assertStringNotContainsString('Redirect Trailing Slashes', (string) file_get_contents(public_path('.htaccess')));
});
