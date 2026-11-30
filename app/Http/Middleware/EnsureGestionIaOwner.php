<?php

namespace App\Http\Middleware;

use App\Support\GestionIa\PanelViewer;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gestión IA G4b «Mis pendientes»: only the owner account (gate `own-gestion-ia-tasks`) reaches these routes; everyone
 * else gets 404, so the screen does not exist for them. Runs BEFORE `auth` and EnsureIdentityIsValid:
 *
 * - a signed-in user who is not the owner (another Admin, Gerencia, a reader, a demoted owner, anyone while no owner is
 *   set): 404;
 * - a member-only panel session (no Tracker login, PanelViewer::SESSION_KEY): 404, not the sign-in page;
 * - a guest with no session at all: passes on to `auth`, which sends them to sign in (the app's convention);
 * - the owner: passes on to EnsureIdentityIsValid, which still checks the identity of the session.
 *
 * The gate reads the stored owner on every request (never cached).
 *
 * Why it implements AuthenticatesRequests (an empty marker interface): the router sorts route middleware by the kernel's
 * priority list, which moves `auth` ahead of the web group's SubstituteBindings and so ahead of any plain middleware
 * listed before it. With the same priority as `auth` this guard keeps its place right before it.
 */
class EnsureGestionIaOwner implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            abort_if($request->hasSession() && $request->session()->has(PanelViewer::SESSION_KEY), 404);

            return $next($request);
        }

        abort_unless(Gate::forUser($user)->allows('own-gestion-ia-tasks'), 404);

        return $next($request);
    }
}
