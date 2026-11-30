<?php

namespace Tests\Feature\Console;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\User;
use Database\Seeders\CompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthCommandsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    private const OTHER_TENANT = '22222222-2222-4222-8222-222222222222';

    // --- companies:set-tenant ------------------------------------------

    public function test_set_tenant_stores_a_lower_cased_guid_on_the_company(): void
    {
        $company = Company::factory()->create(['slug' => 'segurex']);

        $this->artisan('companies:set-tenant', ['slug' => 'segurex', 'tenant_id' => strtoupper(self::TENANT)])
            ->expectsOutputToContain('segurex')
            ->assertExitCode(0);

        $this->assertSame(self::TENANT, $company->fresh()->tenant_id);
    }

    public function test_set_tenant_is_idempotent(): void
    {
        $company = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => self::TENANT]);

        $this->artisan('companies:set-tenant', ['slug' => 'segurex', 'tenant_id' => self::TENANT])->assertExitCode(0);

        $this->assertSame(self::TENANT, $company->fresh()->tenant_id);
    }

    public function test_set_tenant_refuses_a_value_that_is_not_a_guid(): void
    {
        $company = Company::factory()->create(['slug' => 'segurex']);

        $this->artisan('companies:set-tenant', ['slug' => 'segurex', 'tenant_id' => 'contoso.onmicrosoft.com'])
            ->expectsOutputToContain('GUID')
            ->assertExitCode(1);

        $this->assertNull($company->fresh()->tenant_id);
    }

    public function test_set_tenant_refuses_an_unknown_company(): void
    {
        $this->artisan('companies:set-tenant', ['slug' => 'nope', 'tenant_id' => self::TENANT])
            ->expectsOutputToContain('nope')
            ->assertExitCode(1);
    }

    public function test_set_tenant_refuses_a_tenant_already_assigned_to_another_company(): void
    {
        Company::factory()->create(['slug' => 'segurex', 'tenant_id' => self::TENANT]);
        $derivados = Company::factory()->create(['slug' => 'derivados']);

        $this->artisan('companies:set-tenant', ['slug' => 'derivados', 'tenant_id' => self::TENANT])->assertExitCode(1);

        $this->assertNull($derivados->fresh()->tenant_id);
    }

    public function test_the_seeders_never_touch_the_tenant(): void
    {
        $this->seed(CompanySeeder::class);
        $this->artisan('companies:set-tenant', ['slug' => 'segurex', 'tenant_id' => self::TENANT])->assertExitCode(0);

        $this->seed(CompanySeeder::class);

        $this->assertSame(self::TENANT, Company::where('slug', 'segurex')->value('tenant_id'));
    }

    // --- users:create-admin --------------------------------------------

    public function test_create_admin_creates_an_admin_user(): void
    {
        $this->artisan('users:create-admin', ['name' => 'Edward Prueba', 'email' => 'Edward@Segurex.test'])->assertExitCode(0);

        $user = User::sole();
        $this->assertSame('edward@segurex.test', $user->email);
        $this->assertSame('Edward Prueba', $user->name);
        $this->assertSame(UserRole::Admin, $user->role);
        $this->assertNull($user->password, 'Sign-in is Microsoft only: no local password.');
    }

    public function test_create_admin_is_idempotent_by_email(): void
    {
        $this->artisan('users:create-admin', ['name' => 'Edward Prueba', 'email' => 'edward@segurex.test'])->assertExitCode(0);
        $this->artisan('users:create-admin', ['name' => 'Another Name', 'email' => 'EDWARD@segurex.test'])->assertExitCode(0);

        $this->assertSame(1, User::count());
        $this->assertSame('Edward Prueba', User::sole()->name);
        $this->assertSame(UserRole::Admin, User::sole()->role);
    }

    public function test_create_admin_promotes_an_existing_non_admin_and_says_so(): void
    {
        $user = User::factory()->create(['email' => 'edward@segurex.test']);
        $this->assertSame(UserRole::Reader, $user->fresh()->role);

        $this->artisan('users:create-admin', ['name' => 'Edward Prueba', 'email' => 'edward@segurex.test'])
            ->expectsOutputToContain('promoted')
            ->assertExitCode(0);

        $this->assertSame(UserRole::Admin, $user->fresh()->role);
        $this->assertSame(1, User::count());
    }

    public function test_create_admin_refuses_an_invalid_email(): void
    {
        $this->artisan('users:create-admin', ['name' => 'Edward', 'email' => 'not-an-email'])->assertExitCode(1);

        $this->assertSame(0, User::count());
    }

    public function test_create_admin_refuses_an_empty_name(): void
    {
        $this->artisan('users:create-admin', ['name' => '   ', 'email' => 'edward@segurex.test'])->assertExitCode(1);

        $this->assertSame(0, User::count());
    }

    // --- identities:approve --------------------------------------------

    private function pendingRequest(array $attributes = []): IdentityRequest
    {
        $company = Company::factory()->create(['slug' => 'derivados', 'tenant_id' => self::OTHER_TENANT]);

        return IdentityRequest::factory()->create([
            'tenant_id' => self::OTHER_TENANT,
            'object_id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
            'email' => 'edward@derivados.test',
            'company_id' => $company->id,
            ...$attributes,
        ]);
    }

    public function test_approve_moves_the_request_into_identities_for_the_user(): void
    {
        $user = User::factory()->create(['email' => 'edward@segurex.test']);
        $request = $this->pendingRequest();

        $this->artisan('identities:approve', ['request_id' => $request->id, 'user_email' => 'Edward@Segurex.test'])->assertExitCode(0);

        $identity = Identity::sole();
        $this->assertSame($user->id, $identity->user_id);
        $this->assertSame(self::OTHER_TENANT, $identity->tenant_id);
        $this->assertSame('dddddddd-dddd-4ddd-8ddd-dddddddddddd', $identity->object_id);
        $this->assertSame('edward@derivados.test', $identity->email);
        $this->assertSame($request->company_id, $identity->company_id);
        $this->assertDatabaseMissing('identity_requests', ['id' => $request->id]);
        $this->assertSame(UserRole::Reader, $user->fresh()->role, 'Approving an identity never changes the role.');
    }

    public function test_approve_refuses_an_unknown_request(): void
    {
        User::factory()->create(['email' => 'edward@segurex.test']);

        $this->artisan('identities:approve', ['request_id' => 999, 'user_email' => 'edward@segurex.test'])->assertExitCode(1);

        $this->assertSame(0, Identity::count());
    }

    public function test_approve_refuses_an_unknown_user_and_keeps_the_request(): void
    {
        $request = $this->pendingRequest();

        $this->artisan('identities:approve', ['request_id' => $request->id, 'user_email' => 'ghost@segurex.test'])->assertExitCode(1);

        $this->assertSame(0, Identity::count());
        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
    }

    public function test_approve_refuses_when_the_identity_already_belongs_to_another_user(): void
    {
        $owner = User::factory()->create(['email' => 'owner@segurex.test']);
        $other = User::factory()->create(['email' => 'other@segurex.test']);
        $request = $this->pendingRequest();
        Identity::factory()->create([
            'user_id' => $owner->id,
            'company_id' => $request->company_id,
            'tenant_id' => $request->tenant_id,
            'object_id' => $request->object_id,
        ]);

        $this->artisan('identities:approve', ['request_id' => $request->id, 'user_email' => 'other@segurex.test'])
            ->expectsOutputToContain('already')
            ->assertExitCode(1);

        $this->assertSame(0, $other->identities()->count());
        $this->assertSame($owner->id, Identity::sole()->user_id);
        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
    }

    public function test_approve_is_idempotent_when_the_identity_already_belongs_to_the_same_user(): void
    {
        $user = User::factory()->create(['email' => 'edward@segurex.test']);
        $request = $this->pendingRequest();
        Identity::factory()->create([
            'user_id' => $user->id,
            'company_id' => $request->company_id,
            'tenant_id' => $request->tenant_id,
            'object_id' => $request->object_id,
        ]);

        $this->artisan('identities:approve', ['request_id' => $request->id, 'user_email' => 'edward@segurex.test'])->assertExitCode(0);

        $this->assertSame(1, Identity::count());
        $this->assertDatabaseMissing('identity_requests', ['id' => $request->id]);
    }

    public function test_approve_is_all_or_nothing(): void
    {
        $user = User::factory()->create(['email' => 'edward@segurex.test']);
        $request = $this->pendingRequest();
        // Break the delete half of the transaction: the new identity must roll back too.
        IdentityRequest::deleting(fn () => throw new \RuntimeException('boom'));

        try {
            $this->artisan('identities:approve', ['request_id' => $request->id, 'user_email' => 'edward@segurex.test'])->run();
        } catch (\RuntimeException) {
            // expected
        } finally {
            IdentityRequest::flushEventListeners();
        }

        $this->assertSame(0, $user->identities()->count());
        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
    }
}
