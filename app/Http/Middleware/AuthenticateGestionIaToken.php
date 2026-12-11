<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\ApiError;
use App\Models\GestionIaToken;
use App\Models\TrackedApp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the Gestión IA API in: HTTPS, a valid token OF THE ROUTE'S SCOPE, a rate limit. Same rules as AuthenticatePanelToken:
 *
 * - The scope is the middleware parameter: `project` (default, the deliveries routes: a token of one app) or `bridge`
 *   (G3, the hub's bridge routes: the one token without an app). A token of the other scope is unknown here (401).
 *
 * - Plain HTTP is refused before the token is even read (403 https_required): a token sent in clear counts as leaked.
 * - Only `Authorization: Bearer` is read. The token must start with `trk_gia_`; its SHA-256 is looked up among the
 *   project tokens that are not revoked, and compared again in constant time.
 * - Missing, malformed, unknown, revoked, wrong-scope and orphaned tokens all answer the same 401, with no hint.
 * - Failures are counted per client address (10 a minute, then 429 for further failures only); successful calls are
 *   counted per token (60 a minute). The address is right only when TRUSTED_PROXIES lists the real proxy.
 * - The optional second parameter picks the bucket of the successful calls: `changes` (contract 1.5, the hub's cheap
 *   `GET /bridge/changes`) counts in its own bucket of 10 a minute per token, so polling it never spends the 60 of the
 *   other bridge routes, and they never spend its 10.
 * - A project token's app is handed to the controller as the request attribute `gestion_ia_app`; the request never
 *   names it. A bridge token has no app.
 * - `last_used_at` is written at most once a minute. Nothing here logs the header or the token.
 */
class AuthenticateGestionIaToken
{
    public const APP_ATTRIBUTE = 'gestion_ia_app';

    public const TOKEN_ATTRIBUTE = 'gestion_ia_token';

    /** The bucket of `GET /bridge/changes` (contract 1.5). */
    public const BUCKET_CHANGES = 'changes';

    /** Calls a minute per token to `GET /bridge/changes` when the config says nothing usable. */
    public const CHANGES_PER_MINUTE = 10;

    private const MAX_TOKEN_LENGTH = 200;

    public function handle(Request $request, Closure $next, string $scope = GestionIaToken::SCOPE_PROJECT, string $bucket = ''): Response
    {
        $bridge = $scope === GestionIaToken::SCOPE_BRIDGE;

        if ((bool) config('gestion_ia.require_https') && ! $request->isSecure()) {
            return ApiError::response(403, 'https_required', 'Use HTTPS to call this API.');
        }

        $token = $this->authenticate($request, $bridge);
        $app = $bridge ? null : $token?->app;

        if ($token === null || (! $bridge && ! $app instanceof TrackedApp)) {
            $failKey = 'gestion-ia-failed:'.$request->ip();

            if (RateLimiter::tooManyAttempts($failKey, max(1, (int) config('gestion_ia.failed_auth_per_minute')))) {
                return $this->tooMany(RateLimiter::availableIn($failKey));
            }

            RateLimiter::hit($failKey, 60);

            return ApiError::response(401, 'unauthenticated', 'Missing or invalid token.', null, ['WWW-Authenticate' => 'Bearer']);
        }

        [$tokenKey, $limit] = $bucket === self::BUCKET_CHANGES
            ? ['gestion-ia-changes:'.$token->getKey(), max(1, (int) config('gestion_ia.bridge_changes.per_minute', self::CHANGES_PER_MINUTE))]
            : ['gestion-ia-token:'.$token->getKey(), max(1, (int) config('gestion_ia.rate_per_minute'))];

        if (RateLimiter::tooManyAttempts($tokenKey, $limit)) {
            return $this->tooMany(RateLimiter::availableIn($tokenKey));
        }

        RateLimiter::hit($tokenKey, 60);
        $token->touchUsed();

        if ($app instanceof TrackedApp) {
            $request->attributes->set(self::APP_ATTRIBUTE, $app);
        }
        $request->attributes->set(self::TOKEN_ATTRIBUTE, $token);

        return $next($request);
    }

    private function authenticate(Request $request, bool $bridge): ?GestionIaToken
    {
        $plain = $request->bearerToken();

        if (! is_string($plain) || strlen($plain) > self::MAX_TOKEN_LENGTH || ! str_starts_with($plain, GestionIaToken::PREFIX)) {
            return null;
        }

        $hash = GestionIaToken::hashFor($plain);
        $query = GestionIaToken::query()
            ->where('token_hash', $hash)
            ->where('scope', $bridge ? GestionIaToken::SCOPE_BRIDGE : GestionIaToken::SCOPE_PROJECT)
            ->whereNull('revoked_at');
        $token = ($bridge ? $query->whereNull('app_id') : $query->whereNotNull('app_id')->with('app'))->first();

        return $token !== null && hash_equals((string) $token->token_hash, $hash) ? $token : null;
    }

    private function tooMany(int $seconds): Response
    {
        return ApiError::response(429, 'too_many_requests', 'Too many requests. Try again later.', null, ['Retry-After' => (string) max(1, $seconds)]);
    }
}
