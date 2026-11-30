<?php

namespace App\Support\Hardening;

use Illuminate\Http\Request;

/**
 * The Content-Security-Policy nonce of the current request: 128 random bits as 32 hex characters.
 *
 * It lives on the request, not in a container singleton, so it can never leak into the next request
 * (queue workers, Octane, or several requests in one test). The security headers middleware issues
 * a fresh one at the start of every request; Blade prints it through the `@nonce` directive.
 */
final class CspNonce
{
    private const ATTRIBUTE = 'csp_nonce';

    /** A new nonce for this request, replacing any earlier one. */
    public static function issue(Request $request): string
    {
        $nonce = bin2hex(random_bytes(16));
        $request->attributes->set(self::ATTRIBUTE, $nonce);

        return $nonce;
    }

    /** The nonce of this request; issued on first use if the middleware has not run (for example a view rendered by a command). */
    public static function for(Request $request): string
    {
        $nonce = $request->attributes->get(self::ATTRIBUTE);

        return is_string($nonce) && $nonce !== '' ? $nonce : self::issue($request);
    }

    public static function current(): string
    {
        return self::for(request());
    }
}
