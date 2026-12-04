<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateGestionIaToken;
use App\Http\Requests\Api\PublishGestionIaProjectsRequest;
use App\Models\GestionIaToken;
use App\Support\Audit\AuditContext;
use App\Support\GestionIa\ProjectBoard;
use Illuminate\Http\JsonResponse;

/**
 * The hub's bridge for the progress board (G6a, docs/gestion-ia-api.md contract 1.4), behind the bridge token
 * (AuthenticateGestionIaToken:bridge) like the task routes.
 *
 * - PUT projects: the hub publishes every office's progress in one body (upsert by office and milestone id, archive of
 *   what it stops sending; see ProjectBoard). Answers counts and the hub's own unknown app codes only.
 *
 * A database error never reaches the framework's error report: its message and bindings carry the hub's texts. It is
 * logged by exception class only and answered in the API error shape (GuardsBridgeWrites).
 */
class GestionIaBridgeProjectController extends Controller
{
    use GuardsBridgeWrites;

    public function publish(PublishGestionIaProjectsRequest $request): JsonResponse
    {
        $token = $request->attributes->get(AuthenticateGestionIaToken::TOKEN_ATTRIBUTE);
        abort_unless($token instanceof GestionIaToken, 401);
        $offices = $request->offices();

        return $this->guarded('projects', 'publish', fn () => response()->json(
            AuditContext::using(AuditContext::API, null, fn () => ProjectBoard::publish($offices, $token), GestionIaBridgeController::ACTOR),
        ));
    }
}
