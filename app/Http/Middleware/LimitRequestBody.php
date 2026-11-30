<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\ApiError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a request body larger than the route allows, before the route validates or writes it: `413 payload_too_large`
 * in the API error shape. It cannot stop the decoding itself: the framework's global TrimStrings and
 * ConvertEmptyStringsToNull read a JSON body before any route middleware, so the server's own body limit (web server
 * configuration) is what keeps a huge body from being read at all. The limit in bytes is the middleware parameter (default 1 MiB), for example
 * `LimitRequestBody::class.':1048576'`.
 *
 * - A `Content-Length` header over the limit is refused without looking at the body.
 * - Without the header (or with one that understates it) the raw body itself is measured.
 */
class LimitRequestBody
{
    public const DEFAULT_BYTES = 1_048_576;

    public function handle(Request $request, Closure $next, ?string $bytes = null): Response
    {
        $limit = $bytes === null ? self::DEFAULT_BYTES : max(0, (int) $bytes);
        $declared = $request->headers->get('Content-Length');

        if (($declared !== null && ctype_digit($declared) && (int) $declared > $limit) || strlen($request->getContent()) > $limit) {
            return ApiError::response(413, 'payload_too_large', "The body is larger than {$limit} bytes.");
        }

        return $next($request);
    }
}
