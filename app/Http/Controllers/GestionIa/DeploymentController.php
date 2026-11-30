<?php

namespace App\Http\Controllers\GestionIa;

use App\Http\Controllers\Controller;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Support\GestionIa\PanelViewer;
use App\Support\GestionIa\VerifyCheck;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Gestión IA screens B1 (every delivery, newest first, with its filters) and B2 (one delivery: what changed, the QA
 * results, the checks by role with who verified them and the correction a failure made, and the technical report for
 * Admin and the app's «TI y seguridad» role). From G2 an admin can put a verified check back to pending.
 *
 * The route group already checks `view-gestion-ia`; it is checked again here so a route moved by mistake stays closed.
 */
class DeploymentController extends Controller
{
    /** The B1 filters: query value => label. */
    public const FILTERS = [
        'todas' => 'Todas',
        'por-verificar' => 'Por verificar',
        'cerradas' => 'Cerradas',
        'vuelta-atras' => 'Vuelta atrás',
    ];

    public const PER_PAGE = 25;

    public function index(Request $request): View
    {
        Gate::authorize('view-gestion-ia');

        $filter = $request->query('ver');
        $filter = is_string($filter) && array_key_exists($filter, self::FILTERS) ? $filter : 'todas';

        $counts = [];
        foreach (array_keys(self::FILTERS) as $key) {
            $counts[$key] = Deployment::query()->filter($key)->count();
        }

        $deployments = $this->withCounts(Deployment::query()->filter($filter))
            ->with('app:id,code,name')
            ->orderByDesc('deployed_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('gestion-ia.deployments', [
            'deployments' => $deployments,
            'filter' => $filter,
            'filters' => self::FILTERS,
            'counts' => $counts,
        ]);
    }

    public function show(Request $request, int $deploymentId): View
    {
        Gate::authorize('view-gestion-ia');

        $deployment = $this->withCounts(Deployment::query())->with('app:id,code,name')->findOrFail($deploymentId);
        $checks = $deployment->checks()->with('role:id,name')->get();

        // Grouped by role in the order the record named them; a check whose role was deleted is «Sin rol».
        $groups = $checks->groupBy(fn (DeploymentCheck $check) => $check->project_role_id === null ? 'none:'.$check->role_key : 'role:'.$check->project_role_id)
            ->map(fn ($items) => [
                'name' => $items->first()->role?->name ?? 'Sin rol ('.$items->first()->role_key.')',
                'checks' => $items->values(),
                'verified' => $items->where('status', '!=', DeploymentCheck::STATUS_PENDING)->count(),
            ])->values();

        return view('gestion-ia.deployment', [
            'deployment' => $deployment,
            'groups' => $groups,
            // Admins, and (G2) the people of the app's «TI y seguridad» role, matched by the e-mail of the signed-in identity.
            'canSeeReport' => Gate::allows('manage-gestion-ia')
                || (PanelViewer::fromRequest($request)?->isInRole($deployment->app, PanelViewer::SECURITY_ROLE) ?? false),
            'canReset' => Gate::allows('manage-gestion-ia'),
        ]);
    }

    /** G2: an admin puts a verified check back to pending (the only way a sent verification changes). */
    public function resetCheck(Request $request, int $deploymentId, int $checkId, VerifyCheck $verify): RedirectResponse
    {
        Gate::authorize('manage-gestion-ia');

        $message = $verify->reset($request->user(), $deploymentId, $checkId);

        return redirect(route('gestion-ia.deployments.show', $deploymentId).'#prueba-'.$checkId)->with('status', $message);
    }

    /**
     * Totals the screens need, in the same query: all checks, verified ones, failed ones and pending ones older than
     * Deployment::STALE_HOURS (only while the delivery is open).
     *
     * @param  Builder<Deployment>  $query
     * @return Builder<Deployment>
     */
    private function withCounts(Builder $query): Builder
    {
        $staleBefore = now()->subHours(Deployment::STALE_HOURS);

        return $query->withCount([
            'checks',
            'checks as verified_count' => fn (Builder $q) => $q->where('status', '!=', DeploymentCheck::STATUS_PENDING),
            'checks as failed_count' => fn (Builder $q) => $q->where('status', DeploymentCheck::STATUS_FAILED),
            'checks as stale_count' => fn (Builder $q) => $q->where('status', DeploymentCheck::STATUS_PENDING)
                ->where('deployment_checks.created_at', '<', $staleBefore)
                ->whereHas('deployment', fn (Builder $d) => $d->where('status', Deployment::STATUS_OPEN)),
        ]);
    }
}
