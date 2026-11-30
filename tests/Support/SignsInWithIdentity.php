<?php

namespace Tests\Support;

use App\Models\Company;
use App\Models\Identity;
use App\Models\User;

/**
 * Signs a user in the way the Microsoft callback does: an authenticated
 * session that also carries the id of an identity whose tenant is on the
 * allow-list, which is what the EnsureIdentityIsValid middleware checks.
 */
trait SignsInWithIdentity
{
    /**
     * @return Identity the identity stored in the session
     */
    protected function signIn(User $user, ?Company $company = null): Identity
    {
        // A user fresh from the factory lacks the column default (`role`): load it, as a real request would.
        if (! array_key_exists('role', $user->getAttributes())) {
            $user->refresh();
        }

        $company ??= $user->company ?? Company::factory()->create();

        if ($company->tenant_id === null) {
            $company->forceFill(['tenant_id' => fake()->uuid()])->save();
        }

        $identity = Identity::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'tenant_id' => $company->tenant_id,
        ]);

        $this->actingAs($user)->withSession(['identity_id' => $identity->id]);

        return $identity;
    }
}
