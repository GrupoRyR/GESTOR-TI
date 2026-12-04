<?php

namespace App\Http\Controllers\Api;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * A bridge write (contract 1.3 and 1.4) whose database error never reaches the framework's error report: the message
 * and bindings of such an error carry the hub's texts and ids. It is logged by exception class only and answered in the
 * API error shape: a lost race that persists after the retries (deadlock, lock wait timeout, unique-key hit) is
 * `409 conflict`, anything else `500 server_error`. The transaction was rolled back, so nothing changed and the hub sends
 * the same body again.
 */
trait GuardsBridgeWrites
{
    /**
     * @param  string  $subject  what the write saves, in the messages: `tasks` or `projects`
     * @param  callable(): JsonResponse  $write
     */
    private function guarded(string $subject, string $operation, callable $write): JsonResponse
    {
        try {
            return $write();
        } catch (QueryException|PDOException|LostConnectionException $e) {
            // The class only: never the message, the SQL or the bindings.
            Log::error("Gestión IA bridge: the {$subject} {$operation} failed in the database; nothing changed.", ['exception' => $e::class]);

            if (self::isLostRace($e)) {
                return ApiError::response(409, 'conflict', "Another change to these {$subject} was saved at the same time. Nothing changed; send the list again.");
            }

            return ApiError::response(500, 'server_error', 'The '.$subject.' could not be saved. Nothing changed; send the list again later.');
        }
    }

    private static function isLostRace(Throwable $e): bool
    {
        return $e instanceof DeadlockException
            || $e instanceof UniqueConstraintViolationException
            || preg_match('/deadlock|lock wait timeout/i', $e->getMessage()) === 1;
    }
}
