<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Identity;
use App\Models\User;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * Shared helpers for the administration screen tests. Not a test itself (the name does not end in "Test").
 */
abstract class AdminTestCase extends TrackerTestCase
{
    protected const TENANT = '11111111-1111-4111-8111-111111111111';

    protected const OTHER_TENANT = '22222222-2222-4222-8222-222222222222';

    protected const OBJECT = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    /** The company the signed-in account belongs to; its tenant is on the allow-list. */
    protected Company $company;

    /** The identity stored in the session of the signed-in account. */
    protected Identity $sessionIdentity;

    /**
     * Signs in with an identity of a company whose tenant is on the allow-list.
     */
    protected function signInWithRole(UserRole $role, string $slug = 'segurex'): User
    {
        $this->company = Company::query()->where('slug', $slug)->first()
            ?? Company::factory()->create(['slug' => $slug, 'name' => ucfirst($slug), 'tenant_id' => self::TENANT]);
        $user = User::factory()->for($this->company)->create(['role' => $role]);
        $this->sessionIdentity = $this->signIn($user, $this->company);

        return $user;
    }

    protected function signInAsAdmin(): User
    {
        return $this->signInWithRole(UserRole::Admin);
    }
}
