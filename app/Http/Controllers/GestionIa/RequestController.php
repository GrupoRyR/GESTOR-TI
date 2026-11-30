<?php

namespace App\Http\Controllers\GestionIa;

use App\Http\Controllers\Controller;
use App\Models\AppRequest;
use App\Models\AuditEntry;
use App\Models\Identity;
use App\Models\ProjectRole;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use App\Support\GestionIa\RequestDesk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * B3 «Solicitudes» (G3): every request of every app for Admin and Gerencia (the G1 access pattern), with filters by state
 * and app, and the detail (thread, risk, history, screenshot).
 *
 * - Only a signed-in Admin (the owner) authorizes or rejects a request in `por_autorizar`, with one tap; the routes sit
 *   behind `auth`, EnsureIdentityIsValid and `manage-gestion-ia`, so a link, a token or a member-only session never does.
 * - Gerencia reads only. The area approver approves from the panel's «Por aprobar» (PanelRequestController), not here.
 * - Ids are plain numbers looked up after the gate: 403 comes before 404.
 */
class RequestController extends Controller
{
    public const PER_PAGE = 25;

    public function index(Request $request): View
    {
        Gate::authorize('view-gestion-ia');

        $states = array_diff_key(AppRequest::statusLabels(), [AppRequest::STATUS_NEW => true]);
        $state = $request->query('estado');
        $state = is_string($state) && array_key_exists($state, $states) ? $state : null;

        $apps = TrackedApp::query()->whereIn('id', AppRequest::query()->select('app_id'))->orderBy('name')->get(['id', 'code', 'name']);
        $code = $request->query('app');
        $app = is_string($code) ? $apps->firstWhere('code', $code) : null;

        $scope = fn ($query) => $app === null ? $query : $query->where('app_id', $app->id);
        $counts = $scope(AppRequest::query())->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($total) => (int) $total);

        $requests = $scope(AppRequest::query())
            ->when($state !== null, fn ($query) => $query->where('status', $state))
            ->with(['app:id,code,name', 'requesterRole:id,name'])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('gestion-ia.requests', [
            'requests' => $requests,
            'states' => $states,
            'state' => $state,
            'counts' => $counts,
            'apps' => $apps,
            'app' => $app,
            'canAuthorize' => $request->user()?->can('manage-gestion-ia') ?? false,
            'signedInAs' => $this->signedInAs($request),
            'approvers' => $this->approverNames($requests->getCollection()->pluck('app_id')->unique()->all()),
        ]);
    }

    public function show(Request $request, int $requestId): View
    {
        Gate::authorize('view-gestion-ia');

        $item = AppRequest::query()->with(['app:id,code,name', 'requesterRole:id,name', 'messages', 'deployment:id,version,external_id'])->findOrFail($requestId);
        $history = AuditEntry::query()
            ->with('user:id,name')
            ->where('auditable_type', $item->getMorphClass())
            ->where('auditable_id', $item->getKey())
            ->orderBy('id')
            ->get();

        return view('gestion-ia.request', [
            'item' => $item,
            'history' => $history,
            'canAuthorize' => $request->user()?->can('manage-gestion-ia') ?? false,
            'signedInAs' => $this->signedInAs($request),
            'approvers' => $this->approverNames([$item->app_id]),
        ]);
    }

    public function image(int $requestId, CorrectionImageStore $images): Response
    {
        Gate::authorize('view-gestion-ia');

        $item = AppRequest::query()->findOrFail($requestId);

        return $images->fileResponse($item->image_path, $item->image_mime, 'solicitud-'.$item->ref) ?? abort(404);
    }

    public function authorizeRequest(Request $request, int $requestId, RequestDesk $desk): RedirectResponse
    {
        Gate::authorize('manage-gestion-ia');

        return $this->back($requestId, $desk->authorize($request->user(), $requestId));
    }

    public function reject(Request $request, int $requestId, RequestDesk $desk): RedirectResponse
    {
        Gate::authorize('manage-gestion-ia');

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:'.AppRequest::MAX_REASON]],
            ['reason.required' => 'Escribe el motivo: lo verá quien la pidió.', 'reason.max' => 'El motivo no puede superar '.AppRequest::MAX_REASON.' caracteres.'],
        );

        return $this->back($requestId, $desk->rejectAsOwner($request->user(), $requestId, (string) $data['reason']));
    }

    /** The Microsoft account the admin signed in with, shown next to «Autorizar» (the authorization is theirs). */
    private function signedInAs(Request $request): ?string
    {
        $id = $request->session()->get('identity_id');

        return ctype_digit((string) $id) ? Identity::query()->whereKey((int) $id)->value('email') : null;
    }

    /**
     * The name of each app's approver role, for the «waits for …» note.
     *
     * @param  list<int|string>  $appIds
     * @return array<int, string>
     */
    private function approverNames(array $appIds): array
    {
        return ProjectRole::query()
            ->whereIn('app_id', $appIds ?: [0])
            ->where('is_approver', true)
            ->pluck('name', 'app_id')
            ->mapWithKeys(fn ($name, $appId) => [(int) $appId => (string) $name])
            ->all();
    }

    private function back(int $requestId, string $message): RedirectResponse
    {
        return redirect()->route('gestion-ia.requests.show', $requestId)->with('status', $message);
    }
}
