<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Statamic\StaticCaching\Replacers\CsrfTokenReplacer;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;

final readonly class SharedHomepageRender
{
    private const int LIFETIME_SECONDS = 25;

    private const string NONCE_PLACEHOLDER = 'STATAMIC_HOMEPAGE_REQUEST_NONCE';

    public function __construct(private SchemaJsonLdOutputCache $schema) {}

    public function generation(): int
    {
        return $this->schema->currentBust();
    }

    public function get(
        Request $request,
        string $url,
        int $generation,
    ): ?Response {
        $key = $this->key($url, $generation);
        $render = Cache::get($key);

        if (! \is_array($render)
            || ! \is_string($render['schema'] ?? null)
            || ! \is_string($render['html'] ?? null)
            || ! \is_string($render['type'] ?? null)
            || ! \is_bool($render['needs_nonce'] ?? null)
            || ! \is_array($render['allowances'] ?? null)) {
            return null;
        }

        if ($generation !== $this->generation() || \is_string(Cache::get($render['schema']))) {
            Cache::forget($key);

            return null;
        }

        $nonce = $this->nonce();
        if ($render['needs_nonce'] && $nonce === '') {
            return null;
        }

        $request->attributes->set(SecurityHeaders::ALLOWANCES_KEY, $render['allowances']);
        $request->attributes->set(SchemaJsonLdOutputCache::INCOMPLETE_ATTRIBUTE, true);

        return new Response(
            str_replace(self::NONCE_PLACEHOLDER, $nonce, $render['html']),
            200,
            [
                'Content-Type' => $render['type'],
                'Cache-Control' => 'private, no-store',
                'X-Statamic-Uncacheable' => 'true',
            ],
        );
    }

    public function put(
        Request $request,
        Response $response,
        string $url,
        int $generation,
    ): void {
        $schemaKey = $request->attributes->get(SchemaJsonLdOutputCache::DEFERRED_CACHE_KEY_ATTRIBUTE);
        $type = $response->headers->get('Content-Type') ?? 'text/html; charset=UTF-8';

        if (! \is_string($schemaKey)
            || ! str_starts_with($schemaKey, 'schema_templates:json_ld:v'.$generation.':')
            || $response->getStatusCode() !== 200
            || ! str_starts_with($type, 'text/html')
            || $response->headers->get('X-Statamic-Uncacheable') !== 'true'
            || $response->headers->has('X-Statamic-Private')
            || $response->headers->has('X-Statamic-Protected')
            || $response->headers->has('X-Statamic-Draft')
            || $response->headers->has('Set-Cookie')
            || $response->headers->has('Vary')
            || $response->headers->hasCacheControlDirective('no-store')) {
            return;
        }

        $snapshot = clone $response;
        app(CsrfTokenReplacer::class)->prepareResponseToCache($snapshot, $response);
        $html = $snapshot->getContent();
        if ($html === false || $html === '' || str_contains($html, self::NONCE_PLACEHOLDER)) {
            return;
        }

        if ($generation !== $this->generation() || \is_string(Cache::get($schemaKey))) {
            return;
        }

        $nonce = $this->nonce();
        $saved = Cache::put(
            $this->key($url, $generation),
            [
                'schema' => $schemaKey,
                'html' => $nonce === '' ? $html : str_replace($nonce, self::NONCE_PLACEHOLDER, $html),
                'type' => $type,
                'needs_nonce' => $nonce !== '' && str_contains($html, $nonce),
                'allowances' => $request->attributes->get(SecurityHeaders::ALLOWANCES_KEY, []),
            ],
            self::LIFETIME_SECONDS,
        );
        if ($saved) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }
    }

    private function key(
        string $url,
        int $generation,
    ): string {
        return 'shared_homepage_render:'.$generation.':'.hash('sha256', $url);
    }

    private function nonce(): string
    {
        if (! app()->bound(SecurityHeaders::NONCE_KEY)) {
            return '';
        }

        $nonce = app(SecurityHeaders::NONCE_KEY);

        return \is_string($nonce) ? $nonce : '';
    }
}
