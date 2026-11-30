<?php

namespace App\Http\Controllers\Auth;

use App\Auth\Microsoft\IdentityResolver;
use App\Auth\Microsoft\MicrosoftOidcClient;
use App\Auth\Microsoft\MicrosoftSignInException;
use App\Http\Controllers\Controller;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class MicrosoftAuthController extends Controller
{
    private const SESSION_KEY = 'microsoft.auth';

    private const GENERIC_ERROR = 'No pudimos iniciar tu sesión. Inténtalo de nuevo o contacta a TI.';

    public function redirect(Request $request, MicrosoftOidcClient $client): RedirectResponse
    {
        try {
            $authorization = $client->beginAuthorization();
        } catch (MicrosoftSignInException $e) {
            return $this->refuse($e->reason);
        }

        $request->session()->put(self::SESSION_KEY, [
            'state' => $authorization->state,
            'nonce' => $authorization->nonce,
            'code_verifier' => $authorization->codeVerifier,
            'started_at' => now()->getTimestamp(),
        ]);

        // The target is built by the client from fixed configuration, never from request input.
        return redirect()->away($authorization->url);
    }

    public function callback(Request $request, MicrosoftOidcClient $client, IdentityResolver $resolver): RedirectResponse|Response
    {
        // Single use: the pending request is consumed whatever happens next.
        $flow = $request->session()->pull(self::SESSION_KEY);

        $error = $request->query('error');

        if ($error !== null) {
            // Only a sanitized short code is logged; the description is untrusted text.
            return $this->refuse('provider_error:'.preg_replace('/[^a-z_]/', '', strtolower((string) (is_string($error) ? $error : 'invalid'))));
        }

        $code = $request->query('code');
        $state = $request->query('state');

        if (! is_string($code) || $code === '' || ! is_string($state) || $state === '') {
            return $this->refuse('missing_code_or_state');
        }

        if (! is_array($flow) || ! isset($flow['state'], $flow['nonce'], $flow['code_verifier'], $flow['started_at'])) {
            return $this->refuse('no_authorization_request');
        }

        if (now()->getTimestamp() - (int) $flow['started_at'] > (int) config('microsoft.authorization_ttl')) {
            return $this->refuse('authorization_request_expired');
        }

        if (! hash_equals((string) $flow['state'], $state)) {
            return $this->refuse('state_mismatch');
        }

        try {
            $claims = $client->claimsFromCode($code, (string) $flow['code_verifier'], (string) $flow['nonce']);
        } catch (MicrosoftSignInException $e) {
            return $this->refuse($e->reason);
        }

        $resolution = $resolver->resolve($claims);

        if ($resolution->outcome === 'unknown_tenant') {
            Log::warning('Microsoft sign-in refused', ['reason' => 'tenant_not_allowed', 'tenant_id' => $claims->tenantId]);

            return response()->view('auth.tenant-denied', status: 403);
        }

        if ($resolution->outcome === 'pending') {
            Log::info('Microsoft identity pending approval', ['identity_request' => $resolution->request->id]);

            // Gestión IA (G2): a person of a project role who started at an app's verification panel gets a member-only
            // session (never Auth::login) that opens that panel and nothing else. Anyone else, or a sign-in started at the
            // Tracker's own login, still gets the pending page.
            $intended = $this->intendedPath($request);

            if (str_starts_with($intended, '/gestion-ia/panel/') && PanelViewer::isListed($claims)) {
                PanelViewer::startMemberSession($request, $claims);

                return redirect($intended);
            }

            return response()->view('auth.pending', ['email' => $claims->email], 403);
        }

        Auth::login($resolution->user);
        $request->session()->regenerate();
        // A member-only key of the panel never outlives a real sign-in in the same session.
        $request->session()->forget(PanelViewer::SESSION_KEY);
        // Every later request re-checks this identity (EnsureIdentityIsValid).
        $request->session()->put('identity_id', $resolution->identity->id);

        return redirect($this->intendedPath($request));
    }

    private function refuse(string $reason): RedirectResponse
    {
        Log::warning('Microsoft sign-in refused', ['reason' => $reason]);

        return redirect()->route('login')->withErrors(['login' => self::GENERIC_ERROR]);
    }

    /**
     * Only a relative path on this site: anything with another host, a
     * scheme-relative or backslash form, or control characters falls back to /.
     */
    private function intendedPath(Request $request): string
    {
        $intended = $request->session()->pull('url.intended');

        if (! is_string($intended) || $intended === '' || preg_match('/[\x00-\x1f\\\\]/', $intended)) {
            return '/';
        }

        $parts = parse_url($intended);

        if ($parts === false) {
            return '/';
        }

        if (isset($parts['host']) && strcasecmp($parts['host'], $request->getHost()) !== 0) {
            return '/';
        }

        $path = $parts['path'] ?? '/';

        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return '/';
        }

        return $path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
