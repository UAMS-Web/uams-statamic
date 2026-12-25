<?php

declare(strict_types=1);

use App\Support\Http\StatamicPreviewToken;
use Illuminate\Http\Request;
use Statamic\Contracts\Tokens\Token as TokenContract;
use Statamic\Contracts\Tokens\TokenRepository;
use Statamic\Facades\Token;
use Statamic\Http\Controllers\FrontendController;
use Tests\TestCase;

uses(TestCase::class);

covers(StatamicPreviewToken::class);

/**
 * `StatamicPreviewToken::from()` reads the same token as Statamic's
 * `statamicToken()` request macro, typed as nullable (#1890).
 *
 * Each case asserts the expected result and that the macro agrees, so the reader
 * cannot drift from the macro it stands in for. The stored token is written under
 * a name unique to the run and deleted afterwards.
 *
 * @command  php artisan test --compact tests/Feature/Support/Http/StatamicPreviewTokenTest.php
 */
/**
 * A front-end request carrying an optional `token` query value and `X-Statamic-Token` header.
 */
function previewTokenRequest(?string $tokenValue = null, ?string $header = null): Request
{
    $request = Request::create('http://uams-statamic.test/', 'GET', $tokenValue === null ? [] : ['token' => $tokenValue]);

    // Send the header only when one is given
    if ($header !== null) {
        $request->headers->set('X-Statamic-Token', $header);
    }

    return $request;
}

/**
 * The token's name, or null, so the reader and the macro can be compared by value.
 */
function previewTokenName(mixed $token): ?string
{
    return $token instanceof TokenContract ? $token->token() : null;
}

beforeEach(function (): void {
    $this->storedToken = Token::make('kirk'.bin2hex(random_bytes(8)), FrontendController::class);
    Token::save($this->storedToken);
});

afterEach(function (): void {
    Token::delete($this->storedToken);
});

it('reads no token from a request that carries none', function (): void {
    $request = previewTokenRequest();

    expect(StatamicPreviewToken::from($request))->toBeNull()
        ->and(previewTokenName($request->statamicToken()))->toBeNull();
});

it('reads no token for a name that is not stored', function (?string $tokenValue, ?string $header): void {
    $request = previewTokenRequest($tokenValue, $header);

    expect(StatamicPreviewToken::from($request))->toBeNull()
        ->and(previewTokenName($request->statamicToken()))->toBeNull();
})->with([
    'query value' => ['spock0000000000000000', null],
    'header' => [null, 'spock0000000000000000'],
    'empty query value' => ['', null],
]);

it('does not look up an empty token value', function (): void {
    // A repository that would answer any name, so only the empty-value guard can return null
    $this->mock(TokenRepository::class)->shouldNotReceive('find');

    expect(StatamicPreviewToken::from(previewTokenRequest('')))->toBeNull()
        ->and(StatamicPreviewToken::from(previewTokenRequest(header: '')))->toBeNull();
});

it('reads a stored token from the token value or the header, as the macro does', function (string $source): void {
    $name = $this->storedToken->token();
    $request = $source === 'query'
        ? previewTokenRequest($name)
        : previewTokenRequest(null, $name);

    expect(previewTokenName(StatamicPreviewToken::from($request)))->toBe($name)
        ->and(previewTokenName($request->statamicToken()))->toBe($name);
})->with(['query', 'header']);

it('prefers the token value over the header, as the macro does', function (): void {
    $name = $this->storedToken->token();
    $request = previewTokenRequest($name, 'spock0000000000000000');

    expect(previewTokenName(StatamicPreviewToken::from($request)))->toBe($name)
        ->and(previewTokenName($request->statamicToken()))->toBe($name);
});
