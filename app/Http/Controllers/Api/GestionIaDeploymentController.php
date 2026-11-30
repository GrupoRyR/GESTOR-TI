<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateGestionIaToken;
use App\Http\Requests\Api\StoreDeploymentRequest;
use App\Models\AppRequest;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\TrackedApp;
use App\Support\GestionIa\DeploymentConflict;
use App\Support\GestionIa\ReceiveDeployment;
use App\Support\GestionIa\TooManyRoles;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Gestión IA deliveries API (docs/gestion-ia-api.md): an office coordinator sends each deployment record of its app
 * and reads back how its checks are going.
 *
 * - The app is the token's (request attribute set by AuthenticateGestionIaToken); no id or code of an app is read from
 *   the request, and every lookup is scoped to it, so another app's delivery is a 404.
 * - The read route returns states, times and failure reasons only: never names, e-mails or images.
 */
class GestionIaDeploymentController extends Controller
{
    public function store(StoreDeploymentRequest $request, ReceiveDeployment $receive): JsonResponse
    {
        try {
            [$deployment, $created] = $receive->handle($this->app($request), $request->record());
        } catch (DeploymentConflict) {
            return ApiError::response(409, 'reference_conflict', 'That delivery id already exists with a different record.');
        } catch (TooManyRoles $e) {
            return ApiError::response(422, 'too_many_roles', $e->getMessage());
        }

        return response()->json(['data' => $this->present($deployment), 'created' => $created], $created ? 201 : 200);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $deployment = Deployment::query()
            ->where('app_id', $this->app($request)->getKey())
            ->where('external_id', $id)
            ->firstOrFail();

        return response()->json(['data' => $this->present($deployment)]);
    }

    private function app(Request $request): TrackedApp
    {
        $app = $request->attributes->get(AuthenticateGestionIaToken::APP_ATTRIBUTE);

        return $app instanceof TrackedApp ? $app : abort(401);
    }

    /**
     * The delivery as the API shows it.
     *
     * @return array<string, mixed>
     */
    private function present(Deployment $deployment): array
    {
        $checks = $deployment->checks()->get();

        return [
            'id' => $deployment->external_id,
            'office' => $deployment->office,
            'version' => $deployment->version,
            'previous' => $deployment->previous_version,
            'result' => $deployment->result,
            'status' => $deployment->status,
            'summary' => $deployment->summary,
            'deployed_at' => $this->time($deployment->deployed_at),
            'received_at' => $this->time($deployment->created_at),
            'closed_at' => $this->time($deployment->closed_at),
            'checks_total' => $checks->count(),
            'checks_verified' => $checks->where('status', '!=', DeploymentCheck::STATUS_PENDING)->count(),
            'checks' => $checks->map(fn (DeploymentCheck $check) => [
                'position' => (int) $check->position,
                'role' => $check->role_key,
                'text' => $check->text,
                'status' => $check->status,
                'verified_at' => $this->time($check->verified_at),
                'failure_reason' => $check->failure_reason,
            ])->values()->all(),
            // G3 (1.2): the requests this delivery delivered, with their state now.
            'requests' => AppRequest::query()->where('deployment_id', $deployment->getKey())->orderBy('id')->get(['ref', 'status'])
                ->map(fn (AppRequest $request) => ['ref' => $request->ref, 'status' => $request->status])->values()->all(),
        ];
    }

    private function time(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? CarbonImmutable::instance($value)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
