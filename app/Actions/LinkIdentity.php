<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\User;
use App\Support\Audit\AuditRecorder;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Links a pending Microsoft identity to a user. The one place that holds the approve rules, used by
 * `identities:approve` and by the admin screen:
 *
 * - the request row is locked inside a transaction, so two admins cannot approve it twice;
 * - an identity (tenant + object) that already belongs to ANOTHER user is refused;
 * - the identity gets its user, company, tenant, object id and e-mail from the request by property
 *   assignment, never mass assignment, and the request is deleted afterwards;
 * - nothing is ever matched by e-mail: the caller names the user;
 * - STALE_TENANT: the request's company must still hold the request's tenant. If the tenant was moved or cleared
 *   after the person signed in, linking would create an identity that cannot sign in while the screen says
 *   success, so it is refused (reject the request; the person's next sign-in creates a correct one).
 *
 * Lock order (shared with AssignCompanyTenant and UnlinkIdentity): the identity request row first (only this action
 * and RejectIdentityRequest touch it), then all companies by id (this action locks only the request's company, which is enough: it adds access and never removes it), then identities (see AdminAccess for the order of the access decisions).
 *
 * Refusals are DomainExceptions whose message is one of the constants below.
 */
final class LinkIdentity
{
    /** The request was already approved or rejected (or never existed). */
    public const REQUEST_GONE = 'request_gone';

    public const OWNED_BY_OTHER = 'owned_by_other';

    /** The unique key (tenant, object) was taken by a concurrent writer. */
    public const CONFLICT = 'conflict';

    /** The request's company no longer holds the request's tenant. */
    public const STALE_TENANT = 'stale_tenant';

    /**
     * @return IdentityRequest the request that was consumed (already deleted)
     *
     * @throws DomainException
     */
    public function handle(int|string $requestId, User $user): IdentityRequest
    {
        try {
            return DB::transaction(fn () => $this->link($requestId, $user));
        } catch (UniqueConstraintViolationException) {
            throw new DomainException(self::CONFLICT);
        }
    }

    private function link(int|string $requestId, User $user): IdentityRequest
    {
        $request = IdentityRequest::query()->lockForUpdate()->find($requestId);

        if ($request === null) {
            throw new DomainException(self::REQUEST_GONE);
        }

        $identity = Identity::query()
            ->where('tenant_id', $request->tenant_id)
            ->where('object_id', $request->object_id)
            ->first();

        if ($identity !== null && $identity->user_id !== $user->id) {
            throw new DomainException(self::OWNED_BY_OTHER);
        }

        // Locked so a concurrent tenant change waits for this link instead of invalidating it half-way.
        $company = Company::query()->lockForUpdate()->find($request->company_id);

        if ($company === null || $company->tenant_id === null || $company->tenant_id !== $request->tenant_id) {
            throw new DomainException(self::STALE_TENANT);
        }

        if ($identity === null) {
            $identity = new Identity;
            $identity->user_id = $user->id;
            $identity->company_id = $request->company_id;
            $identity->tenant_id = $request->tenant_id;
            $identity->object_id = $request->object_id;
            $identity->email = $request->email;
            $identity->save();
        }

        AuditRecorder::record($identity, null, 'linked', [], [
            'request_id' => $request->id,
            'user_id' => $user->id,
            'company_id' => $identity->company_id,
            'tenant_id' => $identity->tenant_id,
            'object_id' => $identity->object_id,
            'email' => $identity->email,
        ]);

        $request->delete();

        return $request;
    }
}
