<?php

namespace App\Http\Controllers\GestionIa;

use App\Http\Controllers\Controller;
use App\Http\Requests\GestionIa\FailCheckRequest;
use App\Models\TrackedApp;
use App\Support\GestionIa\PanelChecks;
use App\Support\GestionIa\PanelContext;
use App\Support\GestionIa\PanelViewer;
use App\Support\GestionIa\VerifyCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\View\View;

/**
 * The verification panel of an app (G2, screens A1 and A2), shown inside the launcher's iframe on the same site or in its
 * own small window on any other (A6).
 *
 * - No `auth` middleware: the panel decides who is looking itself ({@see PanelViewer}), so a member-only session (a person
 *   of a project role without a Tracker account) reaches it and nothing else.
 * - Without a session it shows «Iniciar sesión». Microsoft refuses to be framed, so that button opens the sign-in in a
 *   top-level popup ({@see signIn()}), which ends on {@see done()}; the framed panel polls {@see status()} and reloads.
 * - The only page that may be framed is {@see show()} (SecurityHeaders, `gestion-ia.panel.show`).
 */
class PanelController extends Controller
{
    public function show(Request $request, TrackedApp $app): View|Response
    {
        $context = PanelContext::fromRequest($request);
        $viewer = PanelViewer::fromRequest($request);

        if ($viewer === null) {
            return view('gestion-ia.panel.sign-in', ['app' => $app, 'context' => $context]);
        }

        if (! $viewer->canOpen($app)) {
            return response()->view('gestion-ia.panel.denied', ['app' => $app, 'context' => $context], 403);
        }

        $deployments = PanelChecks::deployments($viewer, $app);
        $roleNames = $viewer->memberships($app)->map(fn ($member) => $member->role?->name)->filter()->unique()->values();

        return view('gestion-ia.panel.show', [
            'app' => $app,
            'context' => $context,
            'brand' => $viewer->brand,
            'viewer' => $viewer,
            'viewerName' => $viewer->displayName($app),
            'roleNames' => $roleNames,
            'deployments' => $deployments,
            'pending' => PanelChecks::pendingCount($deployments),
            'tabs' => PanelChecks::tabs($viewer, $app, PanelChecks::pendingCount($deployments)),
        ]);
    }

    /** «Iniciar sesión»: remembers where to come back to (a fixed choice) and starts the Microsoft sign-in. */
    public function signIn(Request $request, TrackedApp $app): RedirectResponse
    {
        $target = $request->query('volver') === 'panel'
            ? route('gestion-ia.panel.show', ['app' => $app, 'modo' => PanelContext::WINDOW])
            : route('gestion-ia.panel.done', $app);

        if (PanelViewer::fromRequest($request) !== null) {
            return redirect($target);
        }

        $request->session()->put('url.intended', $target);

        return redirect()->route('auth.microsoft.redirect');
    }

    /** «Salir» of a member-only session: ends it and shows the panel's sign-in screen again. */
    public function signOut(Request $request, TrackedApp $app): RedirectResponse
    {
        PanelViewer::endMemberSession($request);

        return redirect()->route('gestion-ia.panel.show', ['app' => $app] + PanelContext::fromRequest($request)->parameters());
    }

    /** The end of the popup sign-in: says it worked and closes itself (resources/js/gestion-ia-panel.js). */
    public function done(Request $request, TrackedApp $app): View
    {
        return view('gestion-ia.panel.done', ['app' => $app, 'signedIn' => PanelViewer::fromRequest($request) !== null]);
    }

    /** What the framed panel polls after opening the sign-in popup: whether a session exists now, and the badge count. */
    public function status(Request $request, TrackedApp $app): JsonResponse
    {
        $viewer = PanelViewer::fromRequest($request);

        if ($viewer === null) {
            return response()->json(['signed_in' => false, 'pending' => null]);
        }

        return response()->json([
            'signed_in' => true,
            'pending' => $viewer->canOpen($app) ? PanelChecks::pendingCount(PanelChecks::deployments($viewer, $app)) : 0,
        ]);
    }

    public function pass(Request $request, TrackedApp $app, int $checkId, VerifyCheck $verify): RedirectResponse
    {
        $viewer = $this->viewerOrFail($request, $app);
        $message = $verify->pass($viewer, $app, $checkId);

        return $this->back($request, $app, $checkId, $message);
    }

    public function fail(FailCheckRequest $request, TrackedApp $app, int $checkId, VerifyCheck $verify): RedirectResponse
    {
        $viewer = $this->viewerOrFail($request, $app);
        $image = $request->file('image');

        if (! $image instanceof UploadedFile) {
            abort(422);
        }

        $message = $verify->fail($viewer, $app, $checkId, (string) $request->validated('reason'), $image);

        return $this->back($request, $app, $checkId, $message);
    }

    private function viewerOrFail(Request $request, TrackedApp $app): PanelViewer
    {
        $viewer = PanelViewer::fromRequest($request);

        abort_if($viewer === null || ! $viewer->canOpen($app), 403);

        return $viewer;
    }

    private function back(Request $request, TrackedApp $app, int $checkId, string $message): RedirectResponse
    {
        return redirect(route('gestion-ia.panel.show', ['app' => $app] + PanelContext::fromRequest($request)->parameters()).'#prueba-'.$checkId)
            ->with(['panel_status' => $message, 'panel_check' => $checkId]);
    }
}
