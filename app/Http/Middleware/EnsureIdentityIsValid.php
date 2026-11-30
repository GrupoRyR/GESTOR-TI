<?php

namespace App\Http\Middleware;

use App\Models\Identity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Revalidates a live session on every authenticated request. A session is
 * only valid while the identity it was created with still exists, still
 * belongs to the signed-in user and its tenant is still the (non-null) tenant
 * of its company, i.e. still on the allow-list. Removing an identity or a
 * tenant therefore takes effect immediately, not when the session expires.
 *
 * Sessions created before the identity was stored have no identity id and are
 * refused too. A single indexed query does the whole check.
 */
class EnsureIdentityIsValid
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $identityId = $request->session()->get('identity_id');

        $valid = $user !== null
            && ctype_digit((string) $identityId)
            && Identity::query()
                ->join('companies', 'companies.id', '=', 'identities.company_id')
                ->where('identities.id', $identityId)
                ->where('identities.user_id', $user->getAuthIdentifier())
                ->whereNotNull('companies.tenant_id')
                ->whereColumn('companies.tenant_id', 'identities.tenant_id')
                ->exists();

        if ($valid) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors(['login' => 'Tu sesión ya no es válida. Inicia sesión de nuevo.']);
    }
}
