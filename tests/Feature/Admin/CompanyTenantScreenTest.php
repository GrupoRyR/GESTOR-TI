<?php

namespace Tests\Feature\Admin;

use App\Actions\AssignCompanyTenant;
use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Identity;
use DomainException;
use Mockery\MockInterface;

/**
 * The tenant allow-list screen: list companies, set a tenant, clear it (with an explicit confirmation).
 */
class CompanyTenantScreenTest extends AdminTestCase
{
    private function derivados(?string $tenant = null): Company
    {
        return Company::factory()->create(['slug' => 'derivados', 'name' => 'Derivados', 'tenant_id' => $tenant]);
    }

    public function test_the_page_lists_companies_with_their_tenant_and_a_warning_about_clearing(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados();
        Identity::factory()->create(['company_id' => $this->company->id, 'tenant_id' => self::TENANT]);

        $this->get(route('admin.companies.index'))
            ->assertOk()
            ->assertSee('Segurex')
            ->assertSee('Derivados')
            ->assertSee(self::TENANT)
            ->assertSee('Sin tenant: nadie puede iniciar sesión con esta empresa.')
            ->assertSee('nadie de ese tenant podrá iniciar sesión')
            ->assertSee(route('admin.companies.tenant.update', $derivados->id), false);
    }

    public function test_company_names_are_escaped(): void
    {
        $this->signInAsAdmin();
        Company::factory()->create(['name' => '<script>alert(1)</script>', 'slug' => 'evil']);

        $html = $this->get(route('admin.companies.index'))->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_ids_of_the_fields_are_unique_per_page(): void
    {
        $this->signInAsAdmin();
        $this->derivados();

        $html = $this->get(route('admin.companies.index'))->getContent();
        preg_match_all('/\sid="([^"]+)"/', $html, $matches);

        $this->assertSame(array_unique($matches[1]), $matches[1], 'Duplicate ids: '.implode(', ', array_diff_assoc($matches[1], array_unique($matches[1]))));
    }

    public function test_a_tenant_is_stored_trimmed_and_lower_cased_and_audited_with_the_actor(): void
    {
        $admin = $this->signInAsAdmin();
        $derivados = $this->derivados();

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => '  '.strtoupper(self::OTHER_TENANT).' '])
            ->assertRedirect(route('admin.companies.index').'#empresa-'.$derivados->id)
            ->assertSessionHas('status');

        $this->assertSame(self::OTHER_TENANT, $derivados->fresh()->tenant_id);
        $entry = AuditEntry::query()->where('event', 'tenant_changed')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertNull($entry->app_id);
    }

    public function test_a_value_that_is_not_a_guid_is_refused_with_an_error_on_that_company(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados();

        foreach (['contoso.onmicrosoft.com', '1234', self::OTHER_TENANT.'x', ['a']] as $value) {
            $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => $value])
                ->assertSessionHasErrors('tenant_id', null, 'empresa-'.$derivados->id);
        }

        $this->assertNull($derivados->fresh()->tenant_id);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_the_error_page_keeps_what_was_typed_only_for_that_company(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados();

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => 'not-a-guid'])->assertRedirect();
        $html = $this->followingRedirects()->get(route('admin.companies.index'))->getContent();

        $this->assertStringContainsString('El tenant debe ser un GUID', $html);
        $this->assertSame(1, substr_count($html, 'value="not-a-guid"'));
    }

    public function test_an_array_value_does_not_break_the_page_after_the_redirect(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados();

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => ['a', 'b']])->assertSessionHasErrors('tenant_id', null, 'empresa-'.$derivados->id);

        $this->followingRedirects()->get(route('admin.companies.index'))->assertOk();
    }

    public function test_a_tenant_assigned_to_another_company_is_refused(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados();

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => self::TENANT])
            ->assertSessionHasErrors('tenant_id', null, 'empresa-'.$derivados->id);

        $this->assertNull($derivados->fresh()->tenant_id);
    }

    public function test_saving_the_same_tenant_again_is_fine_and_writes_no_audit(): void
    {
        $this->signInAsAdmin();

        $this->put(route('admin.companies.tenant.update', $this->company->id), ['tenant_id' => self::TENANT])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $this->assertSame(0, AuditEntry::count());
    }

    public function test_clearing_requires_the_confirmation_checkbox(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados(self::OTHER_TENANT);

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => ''])
            ->assertSessionHasErrors('confirm_change', null, 'empresa-'.$derivados->id);

        $this->assertSame(self::OTHER_TENANT, $derivados->fresh()->tenant_id);
    }

    public function test_clearing_with_the_confirmation_removes_the_tenant_and_audits_it(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados(self::OTHER_TENANT);

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => '   ', 'confirm_change' => '1'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $this->assertNull($derivados->fresh()->tenant_id);
        $this->assertSame(['tenant_id' => null], AuditEntry::query()->where('event', 'tenant_changed')->sole()->new_values);
    }

    public function test_replacing_a_tenant_that_has_identities_requires_the_confirmation(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados(self::OTHER_TENANT);
        Identity::factory()->count(2)->create(['company_id' => $derivados->id, 'tenant_id' => self::OTHER_TENANT]);
        $new = '33333333-3333-4333-8333-333333333333';

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => $new])
            ->assertSessionHasErrors('confirm_change', null, 'empresa-'.$derivados->id);
        $this->assertSame(self::OTHER_TENANT, $derivados->fresh()->tenant_id);

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => $new, 'confirm_change' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame($new, $derivados->fresh()->tenant_id);
    }

    public function test_the_confirmation_error_says_how_many_identities_will_stop_working(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados(self::OTHER_TENANT);
        Identity::factory()->count(2)->create(['company_id' => $derivados->id, 'tenant_id' => self::OTHER_TENANT]);
        // An identity of an older tenant is already invalid and is not counted.
        Identity::factory()->create(['company_id' => $derivados->id, 'tenant_id' => self::OBJECT]);

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => ''])->assertRedirect();
        $html = $this->followingRedirects()->get(route('admin.companies.index'))->getContent();

        $this->assertStringContainsString('2 identidades dejarán de funcionar', $html);
    }

    public function test_replacing_a_tenant_without_identities_needs_no_confirmation(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados(self::OTHER_TENANT);
        $new = '33333333-3333-4333-8333-333333333333';

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => $new])->assertSessionHasNoErrors();

        $this->assertSame($new, $derivados->fresh()->tenant_id);
    }

    public function test_the_form_shows_how_many_identities_a_change_affects(): void
    {
        $this->signInAsAdmin();

        // The session identity is the only valid one of the signed-in company.
        $this->get(route('admin.companies.index'))->assertOk()->assertSee('1 identidad dejará de funcionar');
    }

    public function test_a_refusal_for_lack_of_admin_access_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados(self::OTHER_TENANT);
        $this->mock(AssignCompanyTenant::class, function (MockInterface $mock) {
            $mock->shouldReceive('handle')->once()->andThrow(new DomainException(AssignCompanyTenant::ADMIN_ACCESS));
        });

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => '', 'confirm_change' => '1'])
            ->assertSessionHas('admin_error', fn (string $message) => str_contains($message, 'administrador'));
    }

    public function test_clearing_a_company_without_tenant_needs_no_confirmation(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados();

        $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => ''])->assertSessionHasNoErrors();
    }

    public function test_the_admin_cannot_change_or_clear_the_tenant_of_the_company_they_signed_in_with(): void
    {
        $this->signInAsAdmin();

        $this->put(route('admin.companies.tenant.update', $this->company->id), ['tenant_id' => '', 'confirm_change' => '1'])
            ->assertSessionHas('admin_error');
        $this->put(route('admin.companies.tenant.update', $this->company->id), ['tenant_id' => self::OTHER_TENANT, 'confirm_change' => '1'])
            ->assertSessionHas('admin_error');

        $this->assertSame(self::TENANT, $this->company->fresh()->tenant_id);
        $this->get(route('admin.companies.index'))->assertOk();
    }

    public function test_only_the_tenant_can_be_written_never_the_slug_or_name(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados();

        $this->put(route('admin.companies.tenant.update', $derivados->id), [
            'tenant_id' => self::OTHER_TENANT, 'slug' => 'hacked', 'name' => 'Hacked', 'id' => 999,
        ])->assertSessionHasNoErrors();

        $derivados->refresh();
        $this->assertSame(['derivados', 'Derivados', self::OTHER_TENANT], [$derivados->slug, $derivados->name, $derivados->tenant_id]);
    }

    public function test_an_unknown_company_is_a_404_for_an_admin_but_a_403_for_everyone_else(): void
    {
        $this->signInAsAdmin();
        $this->put(route('admin.companies.tenant.update', 424242), ['tenant_id' => self::OTHER_TENANT])->assertNotFound();

        foreach ([UserRole::Gerencia, UserRole::Owner, UserRole::Reader] as $role) {
            $this->signInWithRole($role);
            $this->put(route('admin.companies.tenant.update', 424242), ['tenant_id' => self::OTHER_TENANT])->assertForbidden();
        }
    }

    public function test_a_unique_index_hit_between_the_check_and_the_save_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();
        $derivados = $this->derivados();
        $rival = Company::factory()->create();
        $armed = true;
        Company::updating(function () use ($rival, &$armed) {
            if ($armed) {
                Company::query()->getConnection()->table('companies')->where('id', $rival->id)->update(['tenant_id' => self::OTHER_TENANT]);
            }
        });

        try {
            $this->put(route('admin.companies.tenant.update', $derivados->id), ['tenant_id' => self::OTHER_TENANT])
                ->assertSessionHas('admin_error');
        } finally {
            $armed = false;
        }

        $this->assertNull($derivados->fresh()->tenant_id);
    }
}
