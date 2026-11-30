<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\ApiError;
use App\Models\TrackedApp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the Panel API in: HTTPS, a valid bearer token, a rate limit.
 *
 * - The server keeps only the SHA-256 hash of the token (config `panel_api.token_hash`); the one it receives is hashed
 *   and compared in constant time. Only `Authorization: Bearer` is read: never the query string or the body.
 * - Missing, malformed, wrong token, API turned off and app not found all answer the same 401, with no hint.
 * - Failed checks are counted per client address (a guessing limit) and block only further failures; successful calls
 *   are counted per token. The address is right only when TRUSTED_PROXIES lists the real proxy and nothing else.
 * - The app the token may touch comes from configuration and is handed to the controller as the request attribute
 *   `panel_app`. The request never names it.
 * - Nothing here logs the header or the token.
 */
class AuthenticatePanelToken
{
    public const APP_ATTRIBUTE = 'panel_app';

    private const MAX_TOKEN_LENGTH = 200;

    public function handle(Request $request, Closure $next): Response
    {
        // Before reading the token: one sent in clear must be treated as leaked, so it is not even looked at.
        if ((bool) config('panel_api.require_https') && ! $request->isSecure()) {
            return ApiError::response(403, 'https_required', 'Use HTTPS to call this API.');
        }

        $app = $this->authenticate($request);

        // Guessing is limited per client address, but only failures are counted and only failures are blocked: a valid
        // token always gets in, so an address that others spoil (a proxy that is not trusted) cannot lock the Panel out.
        if ($app === null) {
            $failKey = 'panel-api-failed:'.$request->ip();

            if (RateLimiter::tooManyAttempts($failKey, max(1, (int) config('panel_api.failed_auth_per_minute')))) {
                return $this->tooMany(RateLimiter::availableIn($failKey));
            }

            RateLimiter::hit($failKey, 60);

            return ApiError::response(401, 'unauthenticated', 'Missing or invalid token.', null, ['WWW-Authenticate' => 'Bearer']);
        }

        $tokenKey = 'panel-api-token:'.hash('sha256', (string) config('panel_api.token_hash'));
        $limit = max(1, (int) config('panel_api.rate_per_minute'));

        if (RateLimiter::tooManyAttempts($tokenKey, $limit)) {
            return $this->tooMany(RateLimiter::availableIn($tokenKey));
        }

        RateLimiter::hit($tokenKey, 60);
        $request->attributes->set(self::APP_ATTRIBUTE, $app);

        return $next($request);
    }

    private function authenticate(Request $request): ?TrackedApp
    {
        $expected = config('panel_api.token_hash');
        $code = config('panel_api.app_code');

        if (! is_string($expected) || ! preg_match('/^[a-f0-9]{64}$/', $expected) || ! is_string($code) || $code === '') {
            return null;
        }

        $token = $request->bearerToken();

        if (! is_string($token) || $token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return null;
        }

        if (! hash_equals($expected, hash('sha256', $token))) {
            return null;
        }

        return TrackedApp::query()->where('code', $code)->first();
    }

    private function tooMany(int $seconds): Response
    {
        return ApiError::response(429, 'too_many_requests', 'Too many requests. Try again later.', null, ['Retry-After' => (string) max(1, $seconds)]);
    }
}
