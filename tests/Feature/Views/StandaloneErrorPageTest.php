<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Nav;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The pages for 419, 429, 500 and 503 (#2579).
 *
 * Each exception goes to the real exception handler, the call `Kernel::handle()` makes
 * when a request throws, and the assertions read the response a visitor receives. The
 * pages use nothing that can be what failed, so they do not render the site layout.
 *
 * @command  php artisan test --compact tests/Feature/Views/StandaloneErrorPageTest.php
 */

/**
 * Hand an exception to the exception handler as a visitor's request would.
 *
 * @param  string  $accept  The request's `Accept` header
 */
function serveStandaloneError(Throwable $exception, string $accept = 'text/html'): Response
{
    // The debug page would answer in place of the 500 page.
    config(['app.debug' => false]);

    /** @var ExceptionHandler $handler */
    $handler = app(ExceptionHandler::class);

    return $handler->render(
        Request::create('/contact', server: ['HTTP_ACCEPT' => $accept]),
        $exception
    );
}

it('answers with a page that says what to do next', function (int $status, string $heading, string $next, bool $home): void {
    $response = serveStandaloneError(new HttpException($status, 'Framework wording', headers: ['Retry-After' => '120']));
    $body = (string) $response->getContent();

    expect($response->getStatusCode())->toBe($status);
    expect($response->headers->get('Retry-After'))->toBe('120');
    expect($body)
        ->toContain('<html lang="en">')
        ->toContain("<title>{$heading} | UAMS</title>")
        ->toContain("<h1>{$heading}</h1>")
        ->toContain('University of Arkansas for Medical Sciences')
        ->toContain($next)
        ->toContain('prefers-color-scheme: dark')
        ->not->toContain('Framework wording')
        ->not->toContain('<script')
        ->not->toContain('<link');
    expect(substr_count($body, '<h1'))->toBe(1);
    expect(str_contains($body, '<a href="/">'))->toBe($home);
})->with([
    'expired form' => [419, 'This page was open too long', 'what you entered may be lost', true],
    'rate limit' => [429, 'Too many requests', 'Try again in about 2 minutes.', true],
    'server error' => [500, 'Something went wrong', 'check for a confirmation', true],
    'part of the site unavailable' => [503, 'This page is not available right now', 'Try again later', true],
])->coversNothing();

it('says the site is being updated, with no home link, in maintenance mode only', function (): void {
    app()->instance(MaintenanceMode::class, new class implements MaintenanceMode
    {
        /** @param  array<mixed>  $payload */
        public function activate(array $payload): void {}

        public function deactivate(): void {}

        public function active(): bool
        {
            return true;
        }

        /** @return array<mixed> */
        public function data(): array
        {
            return [];
        }
    });

    $response = serveStandaloneError(new HttpException(503));

    expect($response->getStatusCode())->toBe(503);
    expect((string) $response->getContent())
        ->toContain('<h1>This site is being updated</h1>')
        ->not->toContain('<a href="/">');
})->coversNothing();

it('gives the wait that the rate limit reports, rounded up to a minute', function (array $headers, string $wait): void {
    $response = serveStandaloneError(new HttpException(429, headers: $headers));

    expect((string) $response->getContent())->toContain("in a short time. {$wait}</p>");
})->with([
    'under a minute' => [['Retry-After' => 20], 'Try again in about a minute.'],
    'just over a minute' => [['Retry-After' => 61], 'Try again in about 2 minutes.'],
    'most of an hour' => [['Retry-After' => 3540], 'Try again in about 59 minutes.'],
    'a date' => [['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'], 'Wait a while, then try again.'],
    'none' => [[], 'Wait a while, then try again.'],
])->coversNothing();

it('answers an expired form token with the 419 page', function (): void {
    $response = serveStandaloneError(new TokenMismatchException('CSRF token mismatch.'));

    expect($response->getStatusCode())->toBe(419);
    expect((string) $response->getContent())->toContain('<h1>This page was open too long</h1>');
})->coversNothing();

it('links back to the form only when the browser names a page of this site', function (?string $referrer, ?string $link): void {
    $request = Request::create('https://uams.test/!/forms/contact', 'POST', server: array_filter(['HTTP_REFERER' => $referrer]));
    app()->instance('request', $request);

    $body = view('errors.419')->render();

    expect(str_contains($body, 'Open the form again'))->toBe($link !== null);
    expect(str_contains($body, '<a href="'.($link ?? 'https:')))->toBe($link !== null);
})->with([
    'the form page' => ['https://uams.test/contact?topic=a&unit=b', 'https://uams.test/contact?topic=a&amp;unit=b"'],
    'another site' => ['https://example.org/contact', null],
    'a site whose name starts the same' => ['https://uams.test.example.org/contact', null],
    'another scheme' => ['javascript://uams.test/contact', null],
    'no page' => [null, null],
])->coversNothing();

it('never prints the message of an uncaught error', function (): void {
    $response = serveStandaloneError(new RuntimeException('Access denied for user enterprise at ncc-1701'));

    expect($response->getStatusCode())->toBe(500);
    expect((string) $response->getContent())
        ->toContain('<h1>Something went wrong</h1>')
        ->not->toContain('enterprise')
        ->not->toContain('ncc-1701')
        ->not->toContain('RuntimeException');
})->coversNothing();

it('renders the 500 page when the database, cache, globals and navigation cannot be read', function (): void {
    foreach ([DB::class, Cache::class, GlobalSet::class, Nav::class] as $facade) {
        $facade::swap(new class
        {
            /** @param  array<int, mixed>  $arguments */
            public function __call(string $method, array $arguments): never
            {
                throw new RuntimeException('Unavailable');
            }
        });
    }

    expect(fn () => Cache::get('warp-core'))->toThrow(RuntimeException::class, 'Unavailable');

    $response = serveStandaloneError(new RuntimeException('Hull breach'));

    expect($response->getStatusCode())->toBe(500);
    expect((string) $response->getContent())->toContain('<h1>Something went wrong</h1>');
})->coversNothing();

it('puts the nonce of the request on the style block, and leaves it off without one', function (): void {
    expect(view('errors.500')->render())->toMatch('/<style\s*>/');
    expect(view('errors.500', ['csp_nonce' => 'enterprise'])->render())->toMatch('/<style\s+nonce="enterprise"\s*>/');
})->coversNothing();

it('answers a JSON request with JSON', function (int $status): void {
    $response = serveStandaloneError(new HttpException($status, 'Please wait'), 'application/json');

    expect($response->getStatusCode())->toBe($status);
    expect($response->headers->get('Content-Type'))->toBe('application/json');
    expect(json_decode((string) $response->getContent(), true))->toBe(['message' => 'Please wait']);
})->with([419, 429, 500, 503])->coversNothing();
