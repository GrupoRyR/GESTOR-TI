<?php

namespace Tests\Feature\Console;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The artisan commands run the same actions as the admin screens, so the rules and the audit trail are the
 * same; the console has no signed-in actor.
 */
class CommandsShareAdminRulesTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    public function test_approve_writes_an_audit_entry_on_the_console_channel_without_an_actor(): void
    {
        User::factory()->create(['email' => 'ana@segurex.test']);
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);
        $request = IdentityRequest::factory()->create(['tenant_id' => self::TENANT, 'company_id' => $company->id]);

        $this->artisan('identities:approve', ['request_id' => $request->id, 'user_email' => 'ana@segurex.test'])->assertExitCode(0);

        $entry = AuditEntry::sole();
        $this->assertSame('linked', $entry->event);
        $this->assertSame('console', $entry->channel);
        $this->assertNull($entry->user_id);
        $this->assertSame(Identity::sole()->id, $entry->auditable_id);
    }

    public function test_a_refused_approve_writes_no_audit_entry(): void
    {
        $this->artisan('identities:approve', ['request_id' => 999, 'user_email' => 'nobody@segurex.test'])->assertExitCode(1);

        $this->assertSame(0, AuditEntry::count());
    }

    public function test_approve_refuses_a_stale_request_with_a_clear_error_and_keeps_it(): void
    {
        User::factory()->create(['email' => 'ana@segurex.test']);
        $company = Company::factory()->create(['tenant_id' => null]);
        $request = IdentityRequest::factory()->create(['tenant_id' => self::TENANT, 'company_id' => $company->id]);

        $this->artisan('identities:approve', ['request_id' => $request->id, 'user_email' => 'ana@segurex.test'])
            ->expectsOutputToContain('no longer assigned')
            ->assertExitCode(1);

        $this->assertSame(0, Identity::count());
        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
    }

    public function test_create_admin_audits_the_creation_and_the_promotion_on_the_console_channel(): void
    {
        $this->artisan('users:create-admin', ['name' => 'Edward', 'email' => 'edward@segurex.test'])->assertExitCode(0);
        $created = AuditEntry::sole();
        $this->assertSame('user_created', $created->event);
        $this->assertSame('console', $created->channel);
        $this->assertNull($created->user_id);
        $this->assertSame('admin', $created->new_values['role']);

        User::factory()->create(['email' => 'ana@segurex.test']);
        $this->artisan('users:create-admin', ['name' => 'Ana', 'email' => 'ana@segurex.test'])->assertExitCode(0);

        $promoted = AuditEntry::query()->where('event', 'role_changed')->sole();
        $this->assertSame(['role' => 'reader'], $promoted->old_values);
        $this->assertSame(['role' => 'admin'], $promoted->new_values);
        $this->assertSame('console', $promoted->channel);
    }

    public function test_create_admin_on_an_existing_admin_audits_nothing(): void
    {
        User::factory()->admin()->create(['email' => 'edward@segurex.test']);

        $this->artisan('users:create-admin', ['name' => 'Edward', 'email' => 'edward@segurex.test'])->assertExitCode(0);

        $this->assertSame(0, AuditEntry::count());
    }

    public function test_set_tenant_writes_an_audit_entry_on_the_console_channel(): void
    {
        $company = Company::factory()->create(['slug' => 'segurex']);

        $this->artisan('companies:set-tenant', ['slug' => 'segurex', 'tenant_id' => self::TENANT])->assertExitCode(0);

        $entry = AuditEntry::sole();
        $this->assertSame('tenant_changed', $entry->event);
        $this->assertSame('console', $entry->channel);
        $this->assertSame($company->id, $entry->auditable_id);
        $this->assertSame(['tenant_id' => null], $entry->old_values);
        $this->assertSame(['tenant_id' => self::TENANT], $entry->new_values);
    }

    public function test_set_tenant_names_the_company_that_already_holds_the_tenant(): void
    {
        Company::factory()->create(['slug' => 'segurex', 'tenant_id' => self::TENANT]);
        Company::factory()->create(['slug' => 'derivados']);

        $this->artisan('companies:set-tenant', ['slug' => 'derivados', 'tenant_id' => self::TENANT])
            ->expectsOutputToContain('"segurex"')
            ->assertExitCode(1);
    }
}
