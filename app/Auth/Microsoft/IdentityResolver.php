<?php

namespace App\Auth\Microsoft;

use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use Illuminate\Support\Facades\DB;

/**
 * Turns verified Microsoft claims into a sign-in decision.
 *
 * Security core: a user is only ever found through an existing
 * (tenant id, object id) identity. An unknown identity is NEVER turned into a
 * user and NEVER linked by e-mail address, even when a user with the same
 * address exists; it becomes a pending request that an admin links by hand.
 */
final class IdentityResolver
{
    public function resolve(MicrosoftClaims $claims): SignInResolution
    {
        // Tenant allow-list: only a tenant explicitly set on a company counts.
        $company = Company::query()->whereNotNull('tenant_id')->where('tenant_id', $claims->tenantId)->first();

        if ($company === null) {
            return SignInResolution::unknownTenant();
        }

        $identity = Identity::query()
            ->where('tenant_id', $claims->tenantId)
            ->where('object_id', $claims->objectId)
            ->first();

        if ($identity !== null) {
            return DB::transaction(function () use ($identity, $claims) {
                $identity->email = $claims->email;
                $identity->save();

                // The brand follows the identity used to sign in. Assigned
                // explicitly, never from claim data in bulk.
                $user = $identity->user;
                $user->company_id = $identity->company_id;
                $user->save();

                return SignInResolution::signedIn($user, $identity);
            });
        }

        $request = IdentityRequest::query()
            ->where('tenant_id', $claims->tenantId)
            ->where('object_id', $claims->objectId)
            ->first() ?? new IdentityRequest;

        $request->tenant_id = $claims->tenantId;
        $request->object_id = $claims->objectId;
        $request->company_id = $company->id;
        $request->email = $claims->email;
        $request->name = $claims->name;
        $request->last_seen_at = now();
        $request->save();

        return SignInResolution::pending($request);
    }
}
