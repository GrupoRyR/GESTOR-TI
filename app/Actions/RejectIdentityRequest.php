<?php

namespace App\Actions;

use App\Models\IdentityRequest;
use App\Support\Audit\AuditRecorder;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Discards a pending identity request: the person keeps seeing the "pending" page and the
 * request returns the next time they sign in. Recorded in the audit log with the actor.
 *
 * Refusals are DomainExceptions whose message is one of the constants below.
 */
final class RejectIdentityRequest
{
    /** Another admin already approved or rejected it. */
    public const REQUEST_GONE = 'request_gone';

    /**
     * @throws DomainException
     */
    public function handle(int|string $requestId): IdentityRequest
    {
        return DB::transaction(function () use ($requestId): IdentityRequest {
            $request = IdentityRequest::query()->lockForUpdate()->find($requestId);

            if ($request === null) {
                throw new DomainException(self::REQUEST_GONE);
            }

            AuditRecorder::record($request, null, 'rejected', [
                'company_id' => $request->company_id,
                'tenant_id' => $request->tenant_id,
                'object_id' => $request->object_id,
                'email' => $request->email,
            ], []);

            $request->delete();

            return $request;
        });
    }
}
