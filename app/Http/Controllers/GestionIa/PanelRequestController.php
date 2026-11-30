<?php

namespace App\Http\Controllers\GestionIa;

use App\Http\Controllers\Controller;
use App\Http\Requests\GestionIa\PanelTextRequest;
use App\Http\Requests\GestionIa\StoreAppRequestRequest;
use App\Models\AppRequest;
use App\Models\DeploymentCheck;
use App\Models\ProjectRole;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use App\Support\GestionIa\PanelChecks;
use App\Support\GestionIa\PanelContext;
use App\Support\GestionIa\PanelViewer;
use App\Support\GestionIa\RequestDesk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requests from the panel (G3, approved mockup A3, A4, A5) and the area approver's list («Por aprobar», B3 for their
 * app only). Same entry rules as the verification panel ({@see PanelController}): no `auth` middleware, PanelViewer
 * decides who is looking, so a member-only session reaches these pages and nothing else of the Tracker.
 *
 * - Every page is a plain server-rendered form page: tabs are links, nothing needs JavaScript.
 * - A person sees and answers only their own requests of this app; the approver sees the app's requests waiting for
 *   approval. A ref of another person or app is a 404.
 * - These pages may be framed like the panel (SecurityHeaders); the screenshot route may not.
 */
class PanelRequestController extends Controller
{
    /** «Mis solicitudes» lists at most this many, newest first. */
    public const MAX_LISTED = 30;

    public function index(Request $request, TrackedApp $app): View|Response
    {
        return $this->mine($request, $app, null);
    }

    public function show(Request $request, TrackedApp $app, string $ref): View|Response
    {
        return $this->mine($request, $app, $ref);
    }

    /** A4 «Nueva solicitud para esta app», or A3 «Proponer mejora» with `?prueba=<check id>`. */
    public function create(Request $request, TrackedApp $app): View|Response
    {
        [$viewer, $refusal] = $this->viewer($request, $app);
        if ($viewer === null) {
            return $refusal;
        }

        $check = null;
        $prueba = $request->query('prueba', old('check_id'));
        if (is_scalar($prueba) && ctype_digit((string) $prueba)) {
            $query = DeploymentCheck::query()->whereKey((int) $prueba)
                ->whereHas('deployment', fn ($deployment) => $deployment->where('app_id', $app->getKey()));
            $check = PanelChecks::visible($query, $viewer, $app)->firstOrFail();
        }

        return view('gestion-ia.panel.requests.create', $this->common($request, $viewer, $app, $check === null ? 'nueva' : 'pruebas') + [
            'check' => $check,
            'isApprover' => $viewer->isApprover($app),
            'approverRole' => ProjectRole::query()->where('app_id', $app->getKey())->where('is_approver', true)->value('name'),
        ]);
    }

    public function store(StoreAppRequestRequest $request, TrackedApp $app, RequestDesk $desk): RedirectResponse
    {
        $viewer = $this->viewerOrFail($request, $app);
        $image = $request->file('image');

        $filed = $desk->file(
            $viewer,
            $app,
            $request->checkId(),
            (string) $request->validated('title'),
            (string) $request->validated('need'),
            (string) $request->validated('purpose'),
            $image instanceof UploadedFile ? $image : null,
        );

        $message = $filed->status === AppRequest::STATUS_STUDY
            ? 'Solicitud enviada y aprobada: eres el aprobador de esta app. Pasa a estudio con el coordinador.'
            : ($filed->kind === AppRequest::KIND_IMPROVEMENT ? 'Mejora enviada. Espera el visto bueno de tu aprobador.' : 'Solicitud enviada. Espera el visto bueno de tu aprobador.');

        return redirect(route('gestion-ia.panel.requests.show', ['app' => $app, 'ref' => $filed->ref] + PanelContext::fromRequest($request)->parameters()))
            ->with('panel_status', $message);
    }

    public function answer(PanelTextRequest $request, TrackedApp $app, string $ref, RequestDesk $desk): RedirectResponse
    {
        $message = $desk->answer($this->viewerOrFail($request, $app), $app, $ref, $request->text());

        return redirect(route('gestion-ia.panel.requests.show', ['app' => $app, 'ref' => $ref] + PanelContext::fromRequest($request)->parameters()))
            ->with('panel_status', $message);
    }

    /** «Por aprobar»: the app's requests waiting for the area approver (only the approver of this app). */
    public function approvals(Request $request, TrackedApp $app): View|Response
    {
        [$viewer, $refusal] = $this->viewer($request, $app);
        if ($viewer === null) {
            return $refusal;
        }

        if (! $viewer->isApprover($app)) {
            return response()->view('gestion-ia.panel.denied', ['app' => $app, 'context' => PanelContext::fromRequest($request)], 403);
        }

        $waiting = AppRequest::query()
            ->with('requesterRole:id,name')
            ->where('app_id', $app->getKey())
            ->where('status', AppRequest::STATUS_TO_APPROVE)
            ->orderBy('id')
            ->limit(self::MAX_LISTED)
            ->get();

        return view('gestion-ia.panel.requests.approvals', $this->common($request, $viewer, $app, 'aprobar') + ['waiting' => $waiting]);
    }

    public function approve(Request $request, TrackedApp $app, string $ref, RequestDesk $desk): RedirectResponse
    {
        $message = $desk->approve($this->viewerOrFail($request, $app), $app, $ref);

        return $this->backToApprovals($request, $app, $message);
    }

    public function reject(PanelTextRequest $request, TrackedApp $app, string $ref, RequestDesk $desk): RedirectResponse
    {
        $message = $desk->rejectAsApprover($this->viewerOrFail($request, $app), $app, $ref, $request->text());

        return $this->backToApprovals($request, $app, $message);
    }

    /** The screenshot of a request: for its requester, the app's area approver and admins. Never framed. */
    public function image(Request $request, TrackedApp $app, string $ref, CorrectionImageStore $images): Response
    {
        $viewer = $this->viewerOrFail($request, $app);

        $found = AppRequest::query()->where('app_id', $app->getKey())->where('ref', $ref)->first();
        // The approver only while the request waits for them (security review L2).
        $allowed = $found !== null && ($viewer->isAdmin()
            || ($viewer->isApprover($app) && $found->status === AppRequest::STATUS_TO_APPROVE)
            || $found->isFiledBy($viewer->tenantId, $viewer->objectId));

        abort_unless($allowed && $found->hasImage(), 404);

        return $images->fileResponse((string) $found->image_path, (string) $found->image_mime, 'solicitud-'.$found->ref) ?? abort(404);
    }

    /** A5: the list of the person's own requests, and the detail of one of them. */
    private function mine(Request $request, TrackedApp $app, ?string $ref): View|Response
    {
        [$viewer, $refusal] = $this->viewer($request, $app);
        if ($viewer === null) {
            return $refusal;
        }

        $selected = $ref === null ? null : RequestDesk::findOwn($viewer, $app, $ref)->load('messages');

        return view('gestion-ia.panel.requests.index', $this->common($request, $viewer, $app, 'mias') + [
            'requests' => RequestDesk::own($viewer, $app)->limit(self::MAX_LISTED)->get(),
            'selected' => $selected,
        ]);
    }

    /**
     * Who is looking, or the page to answer instead: the panel's sign-in screen (nobody) or 403 (not in a role of this app).
     *
     * @return array{0: ?PanelViewer, 1: ?Response}
     */
    private function viewer(Request $request, TrackedApp $app): array
    {
        $context = PanelContext::fromRequest($request);
        $viewer = PanelViewer::fromRequest($request);

        if ($viewer === null) {
            return [null, response()->view('gestion-ia.panel.sign-in', ['app' => $app, 'context' => $context])];
        }

        if (! $viewer->canOpen($app)) {
            return [null, response()->view('gestion-ia.panel.denied', ['app' => $app, 'context' => $context], 403)];
        }

        return [$viewer, null];
    }

    private function viewerOrFail(Request $request, TrackedApp $app): PanelViewer
    {
        $viewer = PanelViewer::fromRequest($request);

        abort_if($viewer === null || ! $viewer->canOpen($app), 403);

        return $viewer;
    }

    /** @return array<string, mixed> what every page of the panel needs: the head, the tab bar, the context */
    private function common(Request $request, PanelViewer $viewer, TrackedApp $app, string $current): array
    {
        $roleNames = $viewer->memberships($app)->map(fn ($member) => $member->role?->name)->filter()->unique()->values();

        return [
            'app' => $app,
            'context' => PanelContext::fromRequest($request),
            'brand' => $viewer->brand,
            'viewer' => $viewer,
            'subtitle' => collect([
                $viewer->displayName($app),
                $roleNames->isEmpty() ? ($viewer->isAdmin() ? 'administrador' : null) : mb_strtolower($roleNames->implode(', ')),
                $app->name,
            ])->filter()->implode(' · '),
            'tabs' => PanelChecks::tabs($viewer, $app),
            'current' => $current,
        ];
    }

    private function backToApprovals(Request $request, TrackedApp $app, string $message): RedirectResponse
    {
        return redirect(route('gestion-ia.panel.approvals.index', ['app' => $app] + PanelContext::fromRequest($request)->parameters()))
            ->with('panel_status', $message);
    }
}
