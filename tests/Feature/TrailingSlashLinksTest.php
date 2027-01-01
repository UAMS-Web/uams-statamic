<?php

declare(strict_types=1);

use App\Http\Middleware\PrintTrailingSlashes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use PHPUnit\Framework\Assert;
use Statamic\Facades\URL;
use Tests\TestCase;

/**
 * Internal addresses are printed with a trailing slash, as WordPress prints
 * them (UAMS-Web/uams-statamic#2861).
 *
 * @command  php artisan test --compact tests/Feature/TrailingSlashLinksTest.php
 */
uses(TestCase::class);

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

    // `uams-web/aether-search` writes its own page's address by hand, without the slash
    foreach (array_diff($matches[1], ['/health/search']) as $href) {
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

it('turns the setting off again, so routes and stored addresses are unchanged', function (): void {
    /** @var TestCase $test */
    $test = $this->withoutVite();

    $test->get('/health/')->assertOk();

    Assert::assertFalse(URL::isEnforcingTrailingSlashes());
    $test->get('/health/search?q=kirk')->assertOk();
});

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
