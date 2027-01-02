<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\TransformsRequest;
use Illuminate\Http\Request;
use Override;

/**
 * Makes each line break in a submitted form answer one character, as the page counted it (#2894).
 *
 * A browser counts a line break in a `textarea` as one character for `maxlength` and sends it as
 * two (`\r\n`). A `max` rule on the same field would then refuse an answer that the page allowed.
 *
 * Only Statamic's form route is changed. Validation and the stored submission both read the
 * request after this, so they see the same value.
 */
final class NormalizeFormLineBreaks extends TransformsRequest
{
    /**
     * Change the answers of a form submission, and leave any other request as it is.
     *
     * @param  Request  $request  The request.
     * @param  Closure  $next  The rest of the stack.
     */
    #[Override]
    public function handle($request, Closure $next): mixed
    {
        if (! $request->routeIs('statamic.forms.submit')) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }

    /**
     * Write a line break as `\n`.
     *
     * @param  string  $key  The name of the value.
     * @param  mixed  $value  The value, which is not always text.
     */
    #[Override]
    protected function transform($key, $value): mixed
    {
        return is_string($value) ? str_replace("\r\n", "\n", $value) : $value;
    }
}
