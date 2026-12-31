<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use App\Services\SharedHomepageRender;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Statamic\StaticCaching\Replacers\CsrfTokenReplacer;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;

uses(TestCase::class);

covers(SharedHomepageRender::class);

const SHARED_RENDER_URL = 'http://localhost/about';

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    app()->forgetInstance(SecurityHeaders::NONCE_KEY);
});

function sharedRenderKey(int $generation): string
{
    return 'shared_homepage_render:'.$generation.':'.hash('sha256', SHARED_RENDER_URL);
}

function sharedRenderSchemaKey(int $generation): string
{
    return 'schema_templates:json_ld:v'.$generation.':default:en:about:aa:bb';
}

/**
 * @return array<string, mixed>
 */
function storedSharedRender(int $generation): array
{
    return [
        'schema' => sharedRenderSchemaKey($generation),
        'html' => '<style nonce="STATAMIC_HOMEPAGE_REQUEST_NONCE"></style>',
        'type' => 'text/html; charset=ISO-8859-1',
        'needs_nonce' => true,
        'allowances' => ['maps'],
    ];
}

/**
 * Offer a page to the service the way the middleware does, and return what it stored.
 *
 * @param  array<string, string>  $headers
 */
function storeSharedRender(
    int $generation,
    Response $response,
    mixed $schemaKey,
    array $headers = [],
): mixed {
    $request = Request::create(SHARED_RENDER_URL);
    $request->attributes->set(SchemaJsonLdOutputCache::DEFERRED_CACHE_KEY_ATTRIBUTE, $schemaKey);
    $request->attributes->set(SecurityHeaders::ALLOWANCES_KEY, ['maps']);
    $response->headers->add(['X-Statamic-Uncacheable' => 'true', ...$headers]);

    app(SharedHomepageRender::class)->put($request, $response, SHARED_RENDER_URL, $generation);

    return Cache::get(sharedRenderKey($generation));
}

it('serves a stored page with the nonce, type and allowances of the current request', function (): void {
    $service = app(SharedHomepageRender::class);
    $generation = $service->generation();
    Cache::put(sharedRenderKey($generation), storedSharedRender($generation), 60);
    app()->instance(SecurityHeaders::NONCE_KEY, 'this-request');
    $request = Request::create(SHARED_RENDER_URL);

    $response = $service->get($request, SHARED_RENDER_URL, $generation);

    expect($response?->getContent())->toBe('<style nonce="this-request"></style>')
        ->and($response?->getStatusCode())->toBe(200)
        ->and($response?->headers->get('Content-Type'))->toBe('text/html; charset=ISO-8859-1')
        ->and($response?->headers->get('X-Statamic-Uncacheable'))->toBe('true')
        ->and($response?->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($request->attributes->get(SecurityHeaders::ALLOWANCES_KEY))->toBe(['maps'])
        ->and($request->attributes->get(SchemaJsonLdOutputCache::INCOMPLETE_ATTRIBUTE))->toBeTrue();
});

it('ignores a stored page with a missing or wrong part', function (string $part): void {
    $service = app(SharedHomepageRender::class);
    $generation = $service->generation();
    app()->instance(SecurityHeaders::NONCE_KEY, 'this-request');
    Cache::put(sharedRenderKey($generation), [...storedSharedRender($generation), $part => 7], 60);

    expect($service->get(Request::create(SHARED_RENDER_URL), SHARED_RENDER_URL, $generation))->toBeNull();
})->with(['schema', 'html', 'type', 'needs_nonce', 'allowances']);

it('drops a stored page once its metadata is ready', function (): void {
    $service = app(SharedHomepageRender::class);
    $generation = $service->generation();
    app()->instance(SecurityHeaders::NONCE_KEY, 'this-request');
    Cache::put(sharedRenderKey($generation), storedSharedRender($generation), 60);
    Cache::put(sharedRenderSchemaKey($generation), 'Finished metadata', 60);

    expect($service->get(Request::create(SHARED_RENDER_URL), SHARED_RENDER_URL, $generation))->toBeNull()
        ->and(Cache::has(sharedRenderKey($generation)))->toBeFalse();
});

it('drops a stored page from another generation', function (): void {
    $service = app(SharedHomepageRender::class);
    $other = $service->generation() + 1;
    app()->instance(SecurityHeaders::NONCE_KEY, 'this-request');
    Cache::put(sharedRenderKey($other), storedSharedRender($other), 60);

    expect($service->get(Request::create(SHARED_RENDER_URL), SHARED_RENDER_URL, $other))->toBeNull()
        ->and(Cache::has(sharedRenderKey($other)))->toBeFalse();
});

it('does not serve a page that needs a nonce to a request without a usable one', function (mixed $nonce): void {
    $service = app(SharedHomepageRender::class);
    $generation = $service->generation();
    Cache::put(sharedRenderKey($generation), storedSharedRender($generation), 60);
    if ($nonce !== null) {
        app()->instance(SecurityHeaders::NONCE_KEY, $nonce);
    }

    expect($service->get(Request::create(SHARED_RENDER_URL), SHARED_RENDER_URL, $generation))->toBeNull();
})->with(['no nonce' => [null], 'a nonce that is not text' => [42]]);

it('stores a pending page without its nonce or form token', function (): void {
    $generation = app(SharedHomepageRender::class)->generation();
    app()->instance(SecurityHeaders::NONCE_KEY, 'first-guest');
    session()->regenerateToken();
    $response = new Response('<i nonce="first-guest">'.csrf_token().'</i>', 200, ['Content-Type' => 'text/html; charset=ISO-8859-1']);

    expect(storeSharedRender($generation, $response, sharedRenderSchemaKey($generation)))->toBe([
        'schema' => sharedRenderSchemaKey($generation),
        'html' => '<i nonce="STATAMIC_HOMEPAGE_REQUEST_NONCE">'.CsrfTokenReplacer::REPLACEMENT.'</i>',
        'type' => 'text/html; charset=ISO-8859-1',
        'needs_nonce' => true,
        'allowances' => ['maps'],
    ])
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        // The guest who caused the render keeps their own token
        ->and($response->getContent())->toContain(csrf_token());
});

it('stores a page unchanged when the request has no nonce', function (): void {
    $generation = app(SharedHomepageRender::class)->generation();
    $stored = storeSharedRender($generation, new Response('<p>About</p>'), sharedRenderSchemaKey($generation));

    expect($stored)->toMatchArray(['html' => '<p>About</p>', 'needs_nonce' => false]);
});

it('keeps a stored page for 25 seconds', function (): void {
    $this->freezeTime();
    $generation = app(SharedHomepageRender::class)->generation();
    storeSharedRender($generation, new Response('<p>About</p>'), sharedRenderSchemaKey($generation));

    $this->travel(24)->seconds();
    expect(Cache::has(sharedRenderKey($generation)))->toBeTrue();

    $this->travel(1)->seconds();
    expect(Cache::has(sharedRenderKey($generation)))->toBeFalse();
});

it('does not store a response that is not a plain public page', function (int $status, array $headers): void {
    /** @var array<string, string> $headers */
    $generation = app(SharedHomepageRender::class)->generation();

    expect(storeSharedRender($generation, new Response('<p>About</p>', $status), sharedRenderSchemaKey($generation), $headers))->toBeNull();
})->with([
    'an error' => [500, []],
    'another type' => [200, ['Content-Type' => 'application/json']],
    'a page the usual cache can keep' => [200, ['X-Statamic-Uncacheable' => 'false']],
    'a private page' => [200, ['X-Statamic-Private' => 'true']],
    'a protected page' => [200, ['X-Statamic-Protected' => 'true']],
    'a draft' => [200, ['X-Statamic-Draft' => 'true']],
    'a page that sets a cookie' => [200, ['Set-Cookie' => 'visitor=1']],
    'a page that varies' => [200, ['Vary' => 'Cookie']],
    'a page that asks not to be stored' => [200, ['Cache-Control' => 'no-store']],
]);

it('does not store a page whose metadata key is missing or from another generation', function (?string $suffix): void {
    $generation = app(SharedHomepageRender::class)->generation();
    $schemaKey = $suffix === null ? null : 'schema_templates:json_ld:v'.$generation.$suffix;

    expect(storeSharedRender($generation, new Response('<p>About</p>'), $schemaKey))->toBeNull();
})->with(['missing' => [null], 'a longer generation number' => ['0:default:en:about:aa:bb']]);

it('does not store an unreadable or empty page, or one that already holds the placeholder', function (string|false $html): void {
    $generation = app(SharedHomepageRender::class)->generation();
    $response = new class($html) extends Response
    {
        public function __construct(private readonly string|false $html)
        {
            parent::__construct();
        }

        public function getContent(): string|false
        {
            return $this->html;
        }
    };

    expect(storeSharedRender($generation, $response, sharedRenderSchemaKey($generation)))->toBeNull();
})->with([
    'unreadable' => [false],
    'empty' => [''],
    'placeholder' => ['<p>STATAMIC_HOMEPAGE_REQUEST_NONCE</p>'],
]);

it('does not store a page once its metadata is ready', function (): void {
    $generation = app(SharedHomepageRender::class)->generation();
    Cache::put(sharedRenderSchemaKey($generation), 'Finished metadata', 60);

    expect(storeSharedRender($generation, new Response('<p>About</p>'), sharedRenderSchemaKey($generation)))->toBeNull();
});

it('does not store a page rendered for another generation', function (): void {
    $other = app(SharedHomepageRender::class)->generation() + 1;

    expect(storeSharedRender($other, new Response('<p>About</p>'), sharedRenderSchemaKey($other)))->toBeNull();
});
