<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateGestionIaToken;
use App\Http\Requests\Api\PublishGestionIaTasksRequest;
use App\Models\GestionIaToken;
use App\Support\Audit\AuditContext;
use App\Support\GestionIa\TaskBoard;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * The hub's bridge for the owner's manual to-dos (G4b, docs/gestion-ia-api.md contract 1.3), behind the bridge token
 * (AuthenticateGestionIaToken:bridge) like the requests routes.
 *
 * - PUT tasks: the hub publishes its current list (upsert by id, see TaskBoard). Answers counts only.
 * - GET tasks/marks: the owner's «Hecho» marks the hub has not taken yet, as ids and times only.
 * - POST tasks/marks/taken: the hub took those marks. Answers how many were taken now.
 *
 * Nothing in a response is a text the hub did not send: counts, the hub's own ids and the times of the marks. Every change
 * is audited with the actor «Gestión IA (puente)», channel `api`, counts only.
 *
 * A database error in a write never reaches the framework's error report: its message and bindings carry the hub's texts
 * (titles, steps, «why») and ids. It is logged by exception class only and answered in the API error shape: a lost race
 * that persists after the retries (deadlock, lock wait timeout, unique-key hit) is `409 conflict`, anything else
 * `500 server_error`. The transaction was rolled back, so nothing changed and the hub sends the same body again.
 */
class GestionIaBridgeTaskController extends Controller
{
    public function publish(PublishGestionIaTasksRequest $request): JsonResponse
    {
        $token = $this->token($request);
        $tasks = $request->tasks();

        return $this->guarded('publish', fn () => response()->json(
            AuditContext::using(AuditContext::API, null, fn () => TaskBoard::publish($tasks, $token), GestionIaBridgeController::ACTOR),
        ));
    }

    public function marks(): JsonResponse
    {
        return response()->json(['marks' => TaskBoard::marks()]);
    }

    public function taken(Request $request): JsonResponse
    {
        $ids = $request->validate([
            'ids' => ['present', 'array', 'list', 'max:'.TaskBoard::MAX_MARKS],
            'ids.*' => ['required', 'string', 'regex:'.PublishGestionIaTasksRequest::ID_PATTERN],
        ])['ids'];

        $token = $this->token($request);
        $ids = array_values(array_map('strval', $ids));

        return $this->guarded('take', fn () => response()->json([
            'taken' => AuditContext::using(AuditContext::API, null, fn () => TaskBoard::take($ids, $token), GestionIaBridgeController::ACTOR),
        ]));
    }

    private function token(Request $request): GestionIaToken
    {
        $token = $request->attributes->get(AuthenticateGestionIaToken::TOKEN_ATTRIBUTE);
        abort_unless($token instanceof GestionIaToken, 401);

        return $token;
    }

    /** @param  callable(): JsonResponse  $write */
    private function guarded(string $operation, callable $write): JsonResponse
    {
        try {
            return $write();
        } catch (QueryException|PDOException|LostConnectionException $e) {
            // The class only: never the message, the SQL or the bindings.
            Log::error("Gestión IA bridge: the task {$operation} failed in the database; nothing changed.", ['exception' => $e::class]);

            if (self::isLostRace($e)) {
                return ApiError::response(409, 'conflict', 'Another change to these tasks was saved at the same time. Nothing changed; send the list again.');
            }

            return ApiError::response(500, 'server_error', 'The tasks could not be saved. Nothing changed; send the list again later.');
        }
    }

    private static function isLostRace(Throwable $e): bool
    {
        return $e instanceof DeadlockException
            || $e instanceof UniqueConstraintViolationException
            || preg_match('/deadlock|lock wait timeout/i', $e->getMessage()) === 1;
    }
}
