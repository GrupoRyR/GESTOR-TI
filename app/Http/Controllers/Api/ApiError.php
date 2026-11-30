<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;

/**
 * The one error shape of the Panel API: {"error": {"code", "message", "fields"?}} (docs/panel-api.md).
 */
final class ApiError
{
    /**
     * @param  array<string, list<string>>|null  $fields
     * @param  array<string, string>  $headers
     */
    public static function response(int $status, string $code, string $message, ?array $fields = null, array $headers = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($fields !== null) {
            $error['fields'] = $fields;
        }

        return response()->json(['error' => $error], $status, $headers);
    }
}
