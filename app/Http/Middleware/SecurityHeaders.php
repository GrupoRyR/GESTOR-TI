<?php

namespace App\Http\Middleware;

use App\Support\GestionIa\EmbedOrigins;
use App\Support\Hardening\ContentSecurityPolicy;
use App\Support\Hardening\CspNonce;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Global middleware (registered first, so it is the outermost layer): the response of EVERY request gets the security
 * headers, including error pages and redirects. Exceptions thrown inside are turned into responses by the pipeline
 * before they reach this class, so a 403, 404, 419 or 500 page is covered too.
 *
 * - Content-Security-Policy with a nonce issued here for this request only (also handed to Vite so its tags carry it).
 *   Outside production only: Vite's dev server origin is allowed while `public/hot` exists, and the framework's debug
 *   exception page gets no policy (see {@see isFrameworkDebugPage()}). Production is never relaxed.
 * - X-Content-Type-Options, X-Frame-Options, Referrer-Policy, Permissions-Policy, Cross-Origin-Opener-Policy.
 *   X-Frame-Options is DENY and frame-ancestors 'none' everywhere except the Gestión IA panel page, which the configured
 *   host apps may frame (see {@see frameAncestors()}). COOP stays same-origin there too: the panel's sign-in popup never
 *   needs its opener (it polls instead), so nothing is relaxed for it.
 * - Strict-Transport-Security only on a secure request while APP_ENV is production.
 * - Cache-Control: no-store, private on everything that belongs to a session or to the sign-in flow.
 *
 * Static files under /build never pass through PHP; `public/.htaccess` gives them nosniff.
 */
class SecurityHeaders
{
    /** Paths of the sign-in flow: never cached whether or not a session exists yet. */
    private const AUTH_FLOW = ['login', 'logout', 'auth/*'];

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = CspNonce::issue($request);
        Vite::useCspNonce($nonce);

        $response = $next($request);
        // The framework's debug page (never in production) is never framed, whatever the route.
        $frameAncestors = $this->isFrameworkDebugPage($response) ? null : $this->frameAncestors($request, $response);

        if (! $this->isFrameworkDebugPage($response)) {
            $response->headers->set('Content-Security-Policy', ContentSecurityPolicy::header($nonce, $this->developmentOrigin(), $frameAncestors));
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');

        if ($frameAncestors === null) {
            $response->headers->set('X-Frame-Options', 'DENY');
        } else {
            // X-Frame-Options has no list form; browsers that know frame-ancestors ignore it anyway. Left out here only.
            $response->headers->remove('X-Frame-Options');
        }
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', ContentSecurityPolicy::permissionsPolicy());
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        if ($hsts = $this->hsts($request)) {
            $response->headers->set('Strict-Transport-Security', $hsts);
        }

        if ($this->belongsToASession($request, $response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * The routes of the Gestión IA panel that a configured host may frame: its pages and the answers of its forms (G2),
     * and the requests pages of G3. Never the screenshot of a request (`gestion-ia.panel.requests.image`).
     */
    private const FRAMED_ROUTES = [
        'gestion-ia.panel.show',
        'gestion-ia.panel.checks.*',
        'gestion-ia.panel.sign-out',
        'gestion-ia.panel.requests.index',
        'gestion-ia.panel.requests.create',
        'gestion-ia.panel.requests.store',
        'gestion-ia.panel.requests.show',
        'gestion-ia.panel.requests.answer',
        'gestion-ia.panel.approvals.*',
    ];

    /**
     * The one framing exception (Gestión IA G2): the verification panel page (`gestion-ia.panel.show`) and the answers of
     * its forms may be framed by the configured host origins (GESTION_IA_EMBED_ORIGINS, see EmbedOrigins). Every other
     * response, and the panel itself when no origin is configured, gets null here: frame-ancestors 'none' and DENY.
     */
    private function frameAncestors(Request $request, Response $response): ?string
    {
        // The panel page, and every answer its forms can get inside the iframe (a redirect, 403, 404, 419, 422, 429), so an
        // error shows its page instead of the browser's «refused to connect».
        if (! $request->routeIs(...self::FRAMED_ROUTES)) {
            return null;
        }

        $origins = EmbedOrigins::all();

        return $origins === [] ? null : implode(' ', $origins);
    }

    /**
     * The origin of Vite's hot-reload server, only outside production and only while `npm run dev` keeps `public/hot`.
     * In production this is always null, whatever files exist or how APP_DEBUG is set.
     */
    private function developmentOrigin(): ?string
    {
        if ($this->isProduction() || ! Vite::isRunningHot()) {
            return null;
        }

        $contents = @file_get_contents(Vite::hotFile());

        return $contents === false ? null : ContentSecurityPolicy::developmentOrigin($contents);
    }

    /**
     * The framework's debug exception page (APP_DEBUG on, an exception that is not an HTTP one) is a large inline style
     * and script that no sensible policy would allow, and it shows stack traces that must never be public anyway. Outside
     * production, with debug on, it is sent without a Content-Security-Policy; every other header still applies. The app's
     * own error pages (403, 404, 419, ...) are not affected. Production never takes this branch.
     */
    private function isFrameworkDebugPage(Response $response): bool
    {
        return ! $this->isProduction()
            && config('app.debug') === true
            && ($response->exception ?? null) instanceof Throwable
            && ! ($response->exception instanceof HttpExceptionInterface);
    }

    private function isProduction(): bool
    {
        return config('app.env') === 'production';
    }

    private function hsts(Request $request): ?string
    {
        $maxAge = (int) config('security.hsts.max_age');

        if (config('security.hsts.enabled') !== true || $maxAge <= 0) {
            return null;
        }

        if (! $request->isSecure() || ! $this->isProduction()) {
            return null;
        }

        return 'max-age='.$maxAge.(config('security.hsts.include_subdomains') === true ? '; includeSubDomains' : '');
    }

    /**
     * A signed-in user, a browser that sends the session cookie (even if this request ended in a 404 that never started
     * the session), a response that sets a cookie, or a page of the sign-in flow.
     */
    private function belongsToASession(Request $request, Response $response): bool
    {
        return $request->is(...self::AUTH_FLOW)
            || $request->cookies->has((string) config('session.cookie'))
            || $response->headers->getCookies() !== []
            || ($request->hasSession() && $request->user() !== null);
    }
}
