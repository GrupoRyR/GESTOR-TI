<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\User;

/**
 * The identity queue: pending requests, approve to a chosen user, reject, and the list of linked identities.
 */
class IdentityQueueTest extends AdminTestCase
{
    private const HOSTILE = '<script>alert(1)</script>';

    private function derivados(): Company
    {
        return Company::query()->where('slug', 'derivados')->first()
            ?? Company::factory()->create(['slug' => 'derivados', 'name' => 'Derivados', 'tenant_id' => self::OTHER_TENANT]);
    }

    private function pending(array $attributes = []): IdentityRequest
    {
        return IdentityRequest::factory()->create([
            'tenant_id' => self::OTHER_TENANT,
            'object_id' => self::OBJECT,
            'email' => 'ana@derivados.test',
            'name' => 'Ana Pérez',
            'company_id' => $this->derivados()->id,
            ...$attributes,
        ]);
    }

    // --- the page ---------------------------------------------------------

    public function test_the_queue_lists_pending_requests_with_their_details(): void
    {
        $this->signInAsAdmin();
        $request = $this->pending(['last_seen_at' => '2026-11-05 15:30:00']);

        $this->get(route('admin.identities.index'))
            ->assertOk()
            ->assertSee('Ana Pérez')
            ->assertSee('ana@derivados.test')
            ->assertSee('Derivados')
            ->assertSee(self::OTHER_TENANT)
            ->assertSee('05/11/2026 15:30')
            ->assertSee(route('admin.identities.approve', $request->id), false)
            ->assertSee(route('admin.identities.reject', $request->id), false);
    }

    public function test_an_empty_queue_says_so(): void
    {
        $this->signInAsAdmin();

        $this->get(route('admin.identities.index'))->assertOk()->assertSee('No hay solicitudes pendientes.');
    }

    public function test_hostile_names_and_emails_are_escaped(): void
    {
        $this->signInAsAdmin();
        $this->pending(['name' => self::HOSTILE, 'email' => '"><img src=x onerror=alert(2)>@x.test']);
        User::factory()->create(['name' => self::HOSTILE, 'email' => 'u"><b>@x.test']);
        $linked = User::factory()->create(['name' => '<i>Linked</i>']);
        Identity::factory()->create(['user_id' => $linked->id, 'company_id' => $this->company->id, 'tenant_id' => self::TENANT, 'email' => '<u>mail</u>@x.test']);

        $html = $this->get(route('admin.identities.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<i>Linked</i>', $html);
        $this->assertStringNotContainsString('<u>mail</u>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_approve_select_offers_every_user_by_name_and_email_and_selects_none(): void
    {
        $this->signInAsAdmin();
        $this->pending();
        User::factory()->create(['name' => 'Luis Gómez', 'email' => 'luis@segurex.test']);

        $this->get(route('admin.identities.index'))
            ->assertOk()
            ->assertSee('Luis Gómez (luis@segurex.test)')
            ->assertDontSee('selected', false);
    }

    public function test_the_page_lists_linked_identities_per_user_with_their_state(): void
    {
        $admin = $this->signInAsAdmin();
        $reader = User::factory()->reader()->create(['name' => 'Rosa Lector']);
        $derivados = $this->derivados();
        $noTenant = Company::factory()->create(['name' => 'Sin Tenant', 'tenant_id' => null]);
        $ok = Identity::factory()->create(['user_id' => $reader->id, 'company_id' => $derivados->id, 'tenant_id' => self::OTHER_TENANT, 'email' => 'rosa@derivados.test']);
        $stale = Identity::factory()->create(['user_id' => $reader->id, 'company_id' => $noTenant->id, 'tenant_id' => self::OBJECT, 'email' => 'rosa@old.test']);

        $response = $this->get(route('admin.identities.index'))->assertOk();

        $response->assertSee('Rosa Lector')->assertSee('rosa@derivados.test')->assertSee('rosa@old.test');
        $response->assertSee(route('admin.identities.unlink', $ok->id), false);
        $response->assertSee(route('admin.identities.unlink', $stale->id), false);
        $response->assertSee('Sin acceso');
        $response->assertSee('Tu sesión actual');
        $this->assertSame(1, substr_count($response->getContent(), 'Tu sesión actual'), 'Only the session identity of '.$admin->name.' is marked.');
    }

    // --- approve ----------------------------------------------------------

    public function test_approve_links_the_chosen_user_and_audits_with_the_actor(): void
    {
        $admin = $this->signInAsAdmin();
        $request = $this->pending();
        $user = User::factory()->reader()->create(['email' => 'different@segurex.test']);

        $this->post(route('admin.identities.approve', $request->id), ['user_id' => $user->id])
            ->assertRedirect(route('admin.identities.index'))
            ->assertSessionHas('status');

        $identity = Identity::query()->where('object_id', self::OBJECT)->sole();
        $this->assertSame($user->id, $identity->user_id, 'Linked to the chosen user, not matched by e-mail.');
        $this->assertSame('ana@derivados.test', $identity->email);
        $this->assertSame($request->company_id, $identity->company_id);
        $this->assertDatabaseMissing('identity_requests', ['id' => $request->id]);
        $this->assertSame(UserRole::Reader, $user->fresh()->role, 'Approving never changes the role.');

        $entry = AuditEntry::query()->where('event', 'linked')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertNull($entry->app_id);
    }

    public function test_approve_ignores_role_and_company_sent_in_the_form(): void
    {
        $this->signInAsAdmin();
        $request = $this->pending();
        $user = User::factory()->reader()->create();
        $other = Company::factory()->create(['tenant_id' => '33333333-3333-4333-8333-333333333333']);

        $this->post(route('admin.identities.approve', $request->id), [
            'user_id' => $user->id, 'role' => 'admin', 'company_id' => $other->id,
            'tenant_id' => '33333333-3333-4333-8333-333333333333', 'object_id' => 'x', 'email' => 'evil@x.test',
        ])->assertRedirect();

        $identity = Identity::query()->where('object_id', self::OBJECT)->sole();
        $this->assertSame($request->company_id, $identity->company_id);
        $this->assertSame(self::OTHER_TENANT, $identity->tenant_id);
        $this->assertSame('ana@derivados.test', $identity->email);
        $user->refresh();
        $this->assertSame(UserRole::Reader, $user->role);
        $this->assertNotSame($other->id, $user->company_id);
    }

    public function test_approve_requires_an_existing_user_and_changes_nothing_otherwise(): void
    {
        $this->signInAsAdmin();
        $request = $this->pending();

        foreach ([[], ['user_id' => ''], ['user_id' => '999999'], ['user_id' => 'abc'], ['user_id' => ['1']]] as $payload) {
            $this->from(route('admin.identities.index'))
                ->post(route('admin.identities.approve', $request->id), $payload)
                ->assertRedirect(route('admin.identities.index').'#solicitud-'.$request->id)
                ->assertSessionHasErrors('user_id', null, 'solicitud-'.$request->id);
        }

        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
        $this->assertSame(1, Identity::count(), 'Only the session identity.');
    }

    public function test_the_error_is_shown_under_the_select_of_that_request_only(): void
    {
        $this->signInAsAdmin();
        $request = $this->pending();
        $this->pending(['object_id' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'email' => 'bea@derivados.test']);

        $this->post(route('admin.identities.approve', $request->id), ['user_id' => ''])->assertRedirect();
        $html = $this->followingRedirects()->get(route('admin.identities.index'))->getContent();

        $this->assertSame(1, substr_count($html, 'Elige un usuario de la lista.'));
    }

    public function test_approve_refuses_an_identity_owned_by_another_user(): void
    {
        $this->signInAsAdmin();
        $request = $this->pending();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Identity::factory()->create(['user_id' => $owner->id, 'company_id' => $request->company_id, 'tenant_id' => $request->tenant_id, 'object_id' => $request->object_id]);

        $this->post(route('admin.identities.approve', $request->id), ['user_id' => $other->id])
            ->assertRedirect(route('admin.identities.index'))
            ->assertSessionHas('admin_error');

        $this->assertSame($owner->id, Identity::query()->where('object_id', self::OBJECT)->sole()->user_id);
        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_approve_refuses_a_stale_request_whose_tenant_moved_and_says_why(): void
    {
        $this->signInAsAdmin();
        $request = $this->pending();
        $user = User::factory()->create();
        Company::query()->whereKey($request->company_id)->update(['tenant_id' => null]);

        $this->post(route('admin.identities.approve', $request->id), ['user_id' => $user->id])
            ->assertRedirect(route('admin.identities.index'))
            ->assertSessionMissing('status')
            ->assertSessionHas('admin_error', fn (string $message) => str_contains($message, 'tenant'));

        $this->assertSame(0, Identity::query()->where('object_id', self::OBJECT)->count());
        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
    }

    public function test_approve_of_a_request_another_admin_already_resolved_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();
        $user = User::factory()->create();

        $this->post(route('admin.identities.approve', 424242), ['user_id' => $user->id])
            ->assertRedirect(route('admin.identities.index'))
            ->assertSessionHas('admin_error');
    }

    public function test_approve_survives_a_unique_key_race(): void
    {
        $this->signInAsAdmin();
        $request = $this->pending();
        $user = User::factory()->create();
        $rival = User::factory()->create();
        $armed = true;
        Identity::creating(function () use ($request, $rival, &$armed) {
            if ($armed) {
                Identity::query()->getConnection()->table('identities')->insert([
                    'user_id' => $rival->id, 'company_id' => $request->company_id,
                    'tenant_id' => $request->tenant_id, 'object_id' => $request->object_id,
                    'email' => 'x@y.test', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        try {
            $this->post(route('admin.identities.approve', $request->id), ['user_id' => $user->id])
                ->assertRedirect(route('admin.identities.index'))
                ->assertSessionHas('admin_error');
        } finally {
            $armed = false;
        }
    }

    public function test_a_flash_error_is_rendered_as_an_alert(): void
    {
        $this->signInAsAdmin();

        $html = $this->withSession(['admin_error' => 'Algo <b>falló</b>'])->get(route('admin.identities.index'))->getContent();

        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('Algo &lt;b&gt;falló&lt;/b&gt;', $html);
    }

    // --- reject -----------------------------------------------------------

    public function test_reject_deletes_the_request_and_audits_it(): void
    {
        $admin = $this->signInAsAdmin();
        $request = $this->pending();

        $this->delete(route('admin.identities.reject', $request->id))
            ->assertRedirect(route('admin.identities.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('identity_requests', ['id' => $request->id]);
        $entry = AuditEntry::query()->where('event', 'rejected')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertNull($entry->app_id);
    }

    public function test_reject_of_a_request_already_resolved_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();

        $this->delete(route('admin.identities.reject', 424242))
            ->assertRedirect(route('admin.identities.index'))
            ->assertSessionHas('admin_error');
    }

    public function test_a_rejected_person_can_come_back_as_a_new_request(): void
    {
        $this->signInAsAdmin();
        $request = $this->pending();
        $this->delete(route('admin.identities.reject', $request->id));

        $this->assertSame(0, IdentityRequest::count());
        $this->pending();
        $this->assertSame(1, IdentityRequest::count());
    }

    // --- unlink -----------------------------------------------------------

    public function test_unlink_removes_the_identity_and_audits_it(): void
    {
        $admin = $this->signInAsAdmin();
        $reader = User::factory()->reader()->create();
        $identity = Identity::factory()->create(['user_id' => $reader->id, 'company_id' => $this->company->id, 'tenant_id' => self::TENANT]);

        $this->delete(route('admin.identities.unlink', $identity->id))
            ->assertRedirect(route('admin.identities.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('identities', ['id' => $identity->id]);
        $this->assertSame($admin->id, AuditEntry::query()->where('event', 'unlinked')->sole()->user_id);
    }

    public function test_unlink_refuses_the_last_valid_identity_of_another_admin(): void
    {
        $this->signInAsAdmin();
        $other = User::factory()->admin()->create();
        $identity = Identity::factory()->create(['user_id' => $other->id, 'company_id' => $this->company->id, 'tenant_id' => self::TENANT]);

        $this->delete(route('admin.identities.unlink', $identity->id))->assertSessionHas('admin_error');

        $this->assertDatabaseHas('identities', ['id' => $identity->id]);
    }

    public function test_unlink_refuses_the_session_identity_when_it_is_the_only_valid_one(): void
    {
        $this->signInAsAdmin();

        $this->delete(route('admin.identities.unlink', $this->sessionIdentity->id))->assertSessionHas('admin_error');

        $this->assertDatabaseHas('identities', ['id' => $this->sessionIdentity->id]);
    }

    public function test_unlink_of_the_session_identity_is_allowed_with_another_valid_one_and_signs_out_next(): void
    {
        $admin = $this->signInAsAdmin();
        Identity::factory()->create(['user_id' => $admin->id, 'company_id' => $this->company->id, 'tenant_id' => self::TENANT]);

        $this->delete(route('admin.identities.unlink', $this->sessionIdentity->id))->assertSessionHas('status');

        $this->assertDatabaseMissing('identities', ['id' => $this->sessionIdentity->id]);
        $this->get(route('admin.identities.index'))->assertRedirect(route('login'));
    }

    public function test_unlink_of_an_identity_already_gone_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();

        $this->delete(route('admin.identities.unlink', 424242))->assertSessionHas('admin_error');
    }

    // --- throttle ---------------------------------------------------------

    public function test_writes_are_rate_limited_per_admin(): void
    {
        $this->signInAsAdmin();

        for ($i = 0; $i < 30; $i++) {
            $this->delete(route('admin.identities.reject', 424242))->assertRedirect();
        }

        $this->delete(route('admin.identities.reject', 424242))->assertStatus(429);
    }
}
