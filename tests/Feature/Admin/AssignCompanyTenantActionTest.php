<?php

namespace Tests\Feature\Admin;

use App\Actions\AssignCompanyTenant;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Identity;
use App\Models\User;
use App\Support\Audit\AuditContext;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssignCompanyTenantActionTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    private const OTHER = '22222222-2222-4222-8222-222222222222';

    private function refusal(callable $callback): string
    {
        try {
            $callback();
        } catch (DomainException $e) {
            return $e->getMessage();
        }

        $this->fail('Expected the action to refuse.');
    }

    public function test_it_stores_a_trimmed_lower_cased_guid(): void
    {
        $company = Company::factory()->create();

        app(AssignCompanyTenant::class)->handle($company, '  '.strtoupper(self::TENANT).' ');

        $this->assertSame(self::TENANT, $company->fresh()->tenant_id);
    }

    public function test_it_refuses_a_value_that_is_not_a_guid(): void
    {
        $company = Company::factory()->create();

        $this->assertSame(AssignCompanyTenant::INVALID_TENANT, $this->refusal(fn () => app(AssignCompanyTenant::class)->handle($company, 'contoso.onmicrosoft.com')));

        $this->assertNull($company->fresh()->tenant_id);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_it_refuses_a_tenant_assigned_to_another_company_and_names_it(): void
    {
        $holder = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => self::TENANT]);
        $company = Company::factory()->create();

        $this->assertSame(AssignCompanyTenant::TENANT_TAKEN, $this->refusal(fn () => app(AssignCompanyTenant::class)->handle($company, self::TENANT)));

        $this->assertNull($company->fresh()->tenant_id);
        $this->assertSame($holder->id, AssignCompanyTenant::holder(self::TENANT, $company)?->id);
    }

    public function test_it_turns_a_unique_index_hit_into_a_refusal(): void
    {
        $company = Company::factory()->create();
        $rival = Company::factory()->create();
        // Another writer takes the tenant between the check and the update.
        // The listener stays registered for the rest of the process, so it is switched off afterwards
        // (flushEventListeners() would also remove listeners this test did not add).
        $armed = true;
        Company::updating(function () use ($rival, &$armed) {
            if ($armed) {
                DB::table('companies')->where('id', $rival->id)->update(['tenant_id' => self::TENANT]);
            }
        });

        try {
            $this->assertSame(AssignCompanyTenant::TENANT_TAKEN, $this->refusal(fn () => app(AssignCompanyTenant::class)->handle($company, self::TENANT)));
        } finally {
            $armed = false;
        }

        $this->assertNull($company->fresh()->tenant_id);
    }

    public function test_the_database_itself_refuses_two_companies_with_the_same_tenant(): void
    {
        Company::factory()->create(['tenant_id' => self::TENANT]);

        $this->expectException(UniqueConstraintViolationException::class);

        Company::factory()->create(['tenant_id' => self::TENANT]);
    }

    public function test_many_companies_may_have_no_tenant(): void
    {
        Company::factory()->count(3)->create(['tenant_id' => null]);

        $this->assertSame(3, Company::whereNull('tenant_id')->count());
    }

    public function test_clearing_is_allowed(): void
    {
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);

        app(AssignCompanyTenant::class)->handle($company, null);

        $this->assertNull($company->fresh()->tenant_id);
    }

    public function test_a_blank_value_clears_too(): void
    {
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);

        app(AssignCompanyTenant::class)->handle($company, '   ');

        $this->assertNull($company->fresh()->tenant_id);
    }

    public function test_it_is_idempotent_and_records_nothing_when_nothing_changes(): void
    {
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);

        app(AssignCompanyTenant::class)->handle($company, self::TENANT);

        $this->assertSame(self::TENANT, $company->fresh()->tenant_id);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_a_change_is_audited_with_the_actor_and_both_values(): void
    {
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);
        $admin = User::factory()->admin()->create();

        AuditContext::using('web', $admin, fn () => app(AssignCompanyTenant::class)->handle($company, self::OTHER));

        $entry = AuditEntry::sole();
        $this->assertSame('tenant_changed', $entry->event);
        $this->assertSame((new Company)->getMorphClass(), $entry->auditable_type);
        $this->assertSame($company->id, $entry->auditable_id);
        $this->assertNull($entry->app_id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame(['tenant_id' => self::TENANT], $entry->old_values);
        $this->assertSame(['tenant_id' => self::OTHER], $entry->new_values);
    }

    public function test_clearing_is_audited_with_a_null_new_value(): void
    {
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);

        app(AssignCompanyTenant::class)->handle($company, null);

        $this->assertSame(['tenant_id' => null], AuditEntry::sole()->new_values);
    }

    public function test_it_refuses_a_change_that_would_invalidate_the_actors_session_identity(): void
    {
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);
        $admin = User::factory()->admin()->create();
        $session = Identity::factory()->create(['user_id' => $admin->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);

        $this->assertSame(AssignCompanyTenant::SESSION_COMPANY, $this->refusal(fn () => app(AssignCompanyTenant::class)->handle($company, null, $session->id)));
        $this->assertSame(AssignCompanyTenant::SESSION_COMPANY, $this->refusal(fn () => app(AssignCompanyTenant::class)->handle($company, self::OTHER, $session->id)));

        $this->assertSame(self::TENANT, $company->fresh()->tenant_id);
    }

    public function test_a_change_that_would_leave_no_valid_admin_identity_is_refused_and_rolled_back(): void
    {
        $company = Company::factory()->create(['tenant_id' => self::TENANT]);
        $admin = User::factory()->admin()->create();
        Identity::factory()->create(['user_id' => $admin->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);

        // No session identity given (a console caller): the admin-access guard still applies.
        $this->assertSame(AssignCompanyTenant::ADMIN_ACCESS, $this->refusal(fn () => app(AssignCompanyTenant::class)->handle($company, self::OTHER)));

        $this->assertSame(self::TENANT, $company->fresh()->tenant_id);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_two_admins_in_different_companies_cannot_each_cut_the_other_ones_tenant(): void
    {
        $x = Company::factory()->create(['tenant_id' => self::TENANT]);
        $y = Company::factory()->create(['tenant_id' => self::OTHER]);
        $a = User::factory()->admin()->create();
        $b = User::factory()->admin()->create();
        $sessionA = Identity::factory()->create(['user_id' => $a->id, 'company_id' => $x->id, 'tenant_id' => self::TENANT]);
        $sessionB = Identity::factory()->create(['user_id' => $b->id, 'company_id' => $y->id, 'tenant_id' => self::OTHER]);

        // A clears Y: B loses access, A keeps it, so it is allowed.
        app(AssignCompanyTenant::class)->handle($y, null, $sessionA->id);
        $this->assertNull($y->fresh()->tenant_id);

        // B's request was already in flight with a session that is no longer valid. Clearing X would leave nobody.
        $this->assertSame(AssignCompanyTenant::ADMIN_ACCESS, $this->refusal(fn () => app(AssignCompanyTenant::class)->handle($x, null, $sessionB->id)));

        $this->assertSame(self::TENANT, $x->fresh()->tenant_id);
        $this->assertSame(1, AuditEntry::count(), 'Only the first change was recorded.');
    }

    public function test_the_admin_access_guard_allows_a_change_when_another_admin_keeps_access(): void
    {
        $x = Company::factory()->create(['tenant_id' => self::TENANT]);
        $y = Company::factory()->create(['tenant_id' => self::OTHER]);
        $a = User::factory()->admin()->create();
        $b = User::factory()->admin()->create();
        Identity::factory()->create(['user_id' => $a->id, 'company_id' => $x->id, 'tenant_id' => self::TENANT]);
        Identity::factory()->create(['user_id' => $b->id, 'company_id' => $y->id, 'tenant_id' => self::OTHER]);

        app(AssignCompanyTenant::class)->handle($x, null);

        $this->assertNull($x->fresh()->tenant_id);
    }

    public function test_the_admin_access_guard_does_not_apply_before_any_admin_can_sign_in(): void
    {
        // First-time setup: nobody has access yet, so assigning tenants must work.
        $company = Company::factory()->create();
        $reader = User::factory()->reader()->create();
        Identity::factory()->create(['user_id' => $reader->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);

        app(AssignCompanyTenant::class)->handle($company, self::TENANT);

        $this->assertSame(self::TENANT, $company->fresh()->tenant_id);
    }

    public function test_the_session_guard_does_not_apply_to_other_companies_or_to_an_unchanged_tenant(): void
    {
        $mine = Company::factory()->create(['tenant_id' => self::TENANT]);
        $other = Company::factory()->create(['tenant_id' => self::OTHER]);
        $admin = User::factory()->admin()->create();
        $session = Identity::factory()->create(['user_id' => $admin->id, 'company_id' => $mine->id, 'tenant_id' => self::TENANT]);

        app(AssignCompanyTenant::class)->handle($other, null, $session->id);
        app(AssignCompanyTenant::class)->handle($mine, self::TENANT, $session->id);

        $this->assertNull($other->fresh()->tenant_id);
        $this->assertSame(self::TENANT, $mine->fresh()->tenant_id);
    }
}
