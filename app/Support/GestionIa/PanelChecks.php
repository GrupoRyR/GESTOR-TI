<?php

namespace App\Support\GestionIa;

use App\Models\AppRequest;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * What the panel lists for a person (G2, G3): the checks they may verify, and the counts of the panel's tab bar.
 *
 * A check is the person's when it is for one of their roles in the app and was not made for a request, or when it was made
 * for one of their own requests (G3: a deployment that cites a request adds a check for its requester only). An admin
 * reaches every check of the app. {@see VerifyCheck} uses the same rule, so what is listed is what can be verified.
 */
final class PanelChecks
{
    /** At most this many open deliveries are listed, newest first. */
    public const MAX_DELIVERIES = 20;

    /**
     * Narrows a query of checks to the ones the person may see and verify.
     *
     * @template TQuery of Builder<DeploymentCheck>|Relation<DeploymentCheck, *, *>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function visible(Builder|Relation $query, PanelViewer $viewer, TrackedApp $app): Builder|Relation
    {
        $ownRequests = AppRequest::query()
            ->select('id')
            ->where('app_id', $app->getKey())
            ->filedBy($viewer->tenantId, $viewer->objectId);

        // An admin reaches every check of the app except the check of someone else's request: that verdict is the
        // requester's alone (security review L3).
        if ($viewer->isAdmin()) {
            return $query->where(fn (Builder $mine) => $mine->whereNull('app_request_id')->orWhereIn('app_request_id', $ownRequests));
        }

        $roleIds = $viewer->roleIds($app) ?: [0];

        return $query->where(fn (Builder $mine) => $mine
            ->where(fn (Builder $role) => $role->whereIn('project_role_id', $roleIds)->whereNull('app_request_id'))
            ->orWhereIn('app_request_id', $ownRequests));
    }

    /**
     * The open deliveries of the app after a good deployment that have checks for the person, with those checks only.
     *
     * @return Collection<int, Deployment>
     */
    public static function deployments(PanelViewer $viewer, TrackedApp $app): Collection
    {
        $own = fn ($query) => self::visible($query, $viewer, $app);

        return Deployment::query()
            ->where('app_id', $app->getKey())
            ->where('status', Deployment::STATUS_OPEN)
            ->where('result', Deployment::RESULT_OK)
            ->whereHas('checks', $own)
            ->with(['checks' => fn ($query) => $own($query)->with('role:id,name')])
            ->orderByDesc('deployed_at')
            ->orderByDesc('id')
            ->limit(self::MAX_DELIVERIES)
            ->get();
    }

    /** @param  Collection<int, Deployment>  $deployments */
    public static function pendingCount(Collection $deployments): int
    {
        return $deployments->sum(fn (Deployment $deployment) => $deployment->checks->where('status', DeploymentCheck::STATUS_PENDING)->count());
    }

    /**
     * The counts of the panel's tab bar: pending checks, the person's requests waiting for their answer, and (for the
     * area approver) the app's requests waiting for approval.
     *
     * @return array{checks: int, questions: int, approver: bool, approvals: int}
     */
    public static function tabs(PanelViewer $viewer, TrackedApp $app, ?int $checks = null): array
    {
        $approver = $viewer->isApprover($app);

        return [
            'checks' => $checks ?? self::pendingCount(self::deployments($viewer, $app)),
            'questions' => AppRequest::query()
                ->where('app_id', $app->getKey())
                ->filedBy($viewer->tenantId, $viewer->objectId)
                ->where('status', AppRequest::STATUS_QUESTIONS)
                ->count(),
            'approver' => $approver,
            'approvals' => $approver
                ? AppRequest::query()->where('app_id', $app->getKey())->where('status', AppRequest::STATUS_TO_APPROVE)->count()
                : 0,
        ];
    }
}
