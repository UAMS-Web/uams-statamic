<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Http\Request;
use Statamic\Contracts\Tokens\Token;
use Statamic\Contracts\Tokens\TokenRepository;

/**
 * Reads the Statamic preview token a request carries, typed as nullable.
 *
 * Statamic's `statamicToken()` request macro returns the token named by the
 * request's `token` value or its `X-Statamic-Token` header, or null when there is
 * none or it does not exist. Larastan types the macro from the `Token` facade's
 * docblock, which declares `find()` as never null, so a null check on the macro
 * reads as dead code to PHPStan 2.4 (#1890). This reads the same two sources and
 * asks the repository contract, whose `find()` is typed `?Token`, so the check
 * keeps its meaning. A test holds it equal to the macro.
 */
final class StatamicPreviewToken
{
    /**
     * The request's preview token, or null when it carries none or names one that does not exist.
     *
     * @param  Request  $request  The incoming request
     * @return Token|null The stored token, or null
     */
    public static function from(Request $request): ?Token
    {
        // Read the token the way the macro does: the `token` value, then the header
        $token = $request->__get('token') ?? $request->header('X-Statamic-Token');

        // Only a non-empty string can name a token
        if (! \is_string($token) || $token === '') {
            // Return no token
            return null;
        }

        // Ask the repository, whose find() is typed as nullable
        return app(TokenRepository::class)->find($token);
    }
}
