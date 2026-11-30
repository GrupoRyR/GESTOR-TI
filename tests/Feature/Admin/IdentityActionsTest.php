<?php

namespace Tests\Feature\Admin;

use App\Actions\LinkIdentity;
use App\Actions\RejectIdentityRequest;
use App\Actions\UnlinkIdentity;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\User;
use App\Support\Audit\AuditContext;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The rules shared by the identities:approve command and the admin screens.
 */
class IdentityActionsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    private const OBJECT = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private function company(string $slug = 'segurex', ?string $tenant = self::TENANT): Company
    {
        return Company::factory()->create(['slug' => $slug, 'tenant_id' => $tenant]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function pending(?Company $company = null, array $attributes = []): IdentityRequest
    {
        return IdentityRequest::factory()->create([
            'tenant_id' => self::TENANT,
            'object_id' => self::OBJECT,
            'email' => 'ana@segurex.test',
            'company_id' => ($company ?? $this->company())->id,
            ...$attributes,
        ]);
    }

    private function refusal(callable $callback): string
    {
        try {
            $callback();
        } catch (DomainException $e) {
            return $e->getMessage();
        }

        $this->fail('Expected the action to refuse.');
    }

    // --- LinkIdentity ----------------------------------------------------

    public function test_link_creates_the_identity_from_the_request_and_consumes_it(): void
    {
        $request = $this->pending();
        $user = User::factory()->create();

        $returned = app(LinkIdentity::class)->handle($request->id, $user);

        $identity = Identity::sole();
        $this->assertSame($user->id, $identity->user_id);
        $this->assertSame($request->company_id, $identity->company_id);
        $this->assertSame(self::TENANT, $identity->tenant_id);
        $this->assertSame(self::OBJECT, $identity->object_id);
        $this->assertSame('ana@segurex.test', $identity->email);
        $this->assertDatabaseMissing('identity_requests', ['id' => $request->id]);
        $this->assertSame('ana@segurex.test', $returned->email);
    }

    public function test_link_refuses_a_request_that_no_longer_exists(): void
    {
        $user = User::factory()->create();

        $this->assertSame(LinkIdentity::REQUEST_GONE, $this->refusal(fn () => app(LinkIdentity::class)->handle(999, $user)));
        $this->assertSame(0, Identity::count());
    }

    public function test_link_refuses_an_identity_that_belongs_to_another_user_and_keeps_the_request(): void
    {
        $request = $this->pending();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Identity::factory()->create([
            'user_id' => $owner->id, 'company_id' => $request->company_id,
            'tenant_id' => $request->tenant_id, 'object_id' => $request->object_id,
        ]);

        $this->assertSame(LinkIdentity::OWNED_BY_OTHER, $this->refusal(fn () => app(LinkIdentity::class)->handle($request->id, $other)));

        $this->assertSame($owner->id, Identity::sole()->user_id);
        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_link_is_idempotent_for_the_same_user(): void
    {
        $request = $this->pending();
        $user = User::factory()->create();
        Identity::factory()->create([
            'user_id' => $user->id, 'company_id' => $request->company_id,
            'tenant_id' => $request->tenant_id, 'object_id' => $request->object_id,
        ]);

        app(LinkIdentity::class)->handle($request->id, $user);

        $this->assertSame(1, Identity::count());
        $this->assertDatabaseMissing('identity_requests', ['id' => $request->id]);
    }

    public function test_link_turns_a_unique_key_race_into_a_refusal_and_keeps_the_request(): void
    {
        $request = $this->pending();
        $user = User::factory()->create();
        $rival = User::factory()->create();
        // Another writer inserts the same identity between the check and the insert.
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
            $this->assertSame(LinkIdentity::CONFLICT, $this->refusal(fn () => app(LinkIdentity::class)->handle($request->id, $user)));
        } finally {
            $armed = false;
        }

        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
    }

    public function test_link_is_all_or_nothing(): void
    {
        $request = $this->pending();
        $user = User::factory()->create();
        $armed = true;
        IdentityRequest::deleting(function () use (&$armed) {
            if ($armed) {
                throw new \RuntimeException('boom');
            }
        });

        try {
            app(LinkIdentity::class)->handle($request->id, $user);
            $this->fail('Expected the exception to propagate.');
        } catch (\RuntimeException) {
            // expected
        } finally {
            $armed = false;
        }

        $this->assertSame(0, Identity::count());
        $this->assertSame(0, AuditEntry::count());
        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
    }

    public function test_link_records_an_audit_entry_with_the_actor_and_no_app(): void
    {
        $request = $this->pending();
        $user = User::factory()->create();
        $admin = User::factory()->admin()->create();

        AuditContext::using('web', $admin, fn () => app(LinkIdentity::class)->handle($request->id, $user));

        $entry = AuditEntry::sole();
        $identity = Identity::sole();
        $this->assertSame('linked', $entry->event);
        $this->assertSame((new Identity)->getMorphClass(), $entry->auditable_type);
        $this->assertSame($identity->id, $entry->auditable_id);
        $this->assertNull($entry->app_id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertSame($user->id, $entry->new_values['user_id']);
        $this->assertSame($request->id, $entry->new_values['request_id']);
        $this->assertSame(self::OBJECT, $entry->new_values['object_id']);
    }

    public function test_link_refuses_a_request_whose_tenant_moved_to_another_company(): void
    {
        $request = $this->pending();
        $user = User::factory()->create();
        // The tenant was reassigned after the person signed in: the stored company no longer holds it.
        Company::query()->whereKey($request->company_id)->update(['tenant_id' => null]);
        $this->company('derivados', self::TENANT);

        $this->assertSame(LinkIdentity::STALE_TENANT, $this->refusal(fn () => app(LinkIdentity::class)->handle($request->id, $user)));

        $this->assertSame(0, Identity::count());
        $this->assertDatabaseHas('identity_requests', ['id' => $request->id]);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_link_refuses_a_request_whose_company_changed_to_a_different_tenant(): void
    {
        $request = $this->pending();
        $user = User::factory()->create();
        Company::query()->whereKey($request->company_id)->update(['tenant_id' => '33333333-3333-4333-8333-333333333333']);

        $this->assertSame(LinkIdentity::STALE_TENANT, $this->refusal(fn () => app(LinkIdentity::class)->handle($request->id, $user)));
    }

    // --- RejectIdentityRequest -------------------------------------------

    public function test_reject_deletes_the_request_and_audits_it(): void
    {
        $request = $this->pending();
        $admin = User::factory()->admin()->create();

        AuditContext::using('web', $admin, fn () => app(RejectIdentityRequest::class)->handle($request->id));

        $this->assertDatabaseMissing('identity_requests', ['id' => $request->id]);
        $this->assertSame(0, Identity::count());
        $entry = AuditEntry::sole();
        $this->assertSame('rejected', $entry->event);
        $this->assertSame((new IdentityRequest)->getMorphClass(), $entry->auditable_type);
        $this->assertSame($request->id, $entry->auditable_id);
        $this->assertNull($entry->app_id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame(self::OBJECT, $entry->old_values['object_id']);
    }

    public function test_reject_refuses_a_request_that_no_longer_exists(): void
    {
        $this->assertSame(RejectIdentityRequest::REQUEST_GONE, $this->refusal(fn () => app(RejectIdentityRequest::class)->handle(999)));
        $this->assertSame(0, AuditEntry::count());
    }

    // --- UnlinkIdentity --------------------------------------------------

    /**
     * An admin whose session identity is valid.
     *
     * @return array{User, Identity}
     */
    private function adminWithSession(): array
    {
        $company = $this->company('segurex', self::TENANT);
        $admin = User::factory()->admin()->create();
        $session = Identity::factory()->create(['user_id' => $admin->id, 'company_id' => $company->id, 'tenant_id' => self::TENANT]);

        return [$admin, $session];
    }

    public function test_unlink_removes_an_identity_of_a_reader_even_if_it_is_their_last(): void
    {
        [$admin, $session] = $this->adminWithSession();
        $reader = User::factory()->reader()->create();
        $identity = Identity::factory()->create(['user_id' => $reader->id, 'company_id' => $session->company_id, 'tenant_id' => self::TENANT]);

        AuditContext::using('web', $admin, fn () => app(UnlinkIdentity::class)->handle($admin, $identity->id, $session->id));

        $this->assertDatabaseMissing('identities', ['id' => $identity->id]);
        $entry = AuditEntry::sole();
        $this->assertSame('unlinked', $entry->event);
        $this->assertSame($identity->id, $entry->auditable_id);
        $this->assertNull($entry->app_id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame($reader->id, $entry->old_values['user_id']);
    }

    public function test_unlink_refuses_the_last_valid_identity_of_another_admin(): void
    {
        [$admin, $session] = $this->adminWithSession();
        $other = User::factory()->admin()->create();
        $identity = Identity::factory()->create(['user_id' => $other->id, 'company_id' => $session->company_id, 'tenant_id' => self::TENANT]);

        $this->assertSame(UnlinkIdentity::LAST_ADMIN_IDENTITY, $this->refusal(fn () => app(UnlinkIdentity::class)->handle($admin, $identity->id, $session->id)));

        $this->assertDatabaseHas('identities', ['id' => $identity->id]);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_unlink_allows_an_admin_identity_when_another_valid_one_remains(): void
    {
        [$admin, $session] = $this->adminWithSession();
        $other = User::factory()->admin()->create();
        $keep = Identity::factory()->create(['user_id' => $other->id, 'company_id' => $session->company_id, 'tenant_id' => self::TENANT]);
        $drop = Identity::factory()->create(['user_id' => $other->id, 'company_id' => $session->company_id, 'tenant_id' => self::TENANT]);

        app(UnlinkIdentity::class)->handle($admin, $drop->id, $session->id);

        $this->assertDatabaseMissing('identities', ['id' => $drop->id]);
        $this->assertDatabaseHas('identities', ['id' => $keep->id]);
    }

    public function test_unlink_does_not_count_an_invalid_identity_as_the_one_that_remains(): void
    {
        [$admin, $session] = $this->adminWithSession();
        $other = User::factory()->admin()->create();
        $noTenant = $this->company('derivados', null);
        // A valid one, plus one whose company has no tenant on the allow-list (cannot sign in).
        $valid = Identity::factory()->create(['user_id' => $other->id, 'company_id' => $session->company_id, 'tenant_id' => self::TENANT]);
        Identity::factory()->create(['user_id' => $other->id, 'company_id' => $noTenant->id, 'tenant_id' => self::OBJECT]);

        $this->assertSame(UnlinkIdentity::LAST_ADMIN_IDENTITY, $this->refusal(fn () => app(UnlinkIdentity::class)->handle($admin, $valid->id, $session->id)));
    }

    public function test_unlink_allows_removing_an_invalid_identity_of_an_admin_who_keeps_a_valid_one(): void
    {
        [$admin, $session] = $this->adminWithSession();
        $other = User::factory()->admin()->create();
        $noTenant = $this->company('derivados', null);
        Identity::factory()->create(['user_id' => $other->id, 'company_id' => $session->company_id, 'tenant_id' => self::TENANT]);
        $stale = Identity::factory()->create(['user_id' => $other->id, 'company_id' => $noTenant->id, 'tenant_id' => self::OBJECT]);

        app(UnlinkIdentity::class)->handle($admin, $stale->id, $session->id);

        $this->assertDatabaseMissing('identities', ['id' => $stale->id]);
    }

    public function test_unlink_allows_removing_the_only_identity_of_an_admin_when_it_cannot_sign_in_anyway(): void
    {
        [$admin, $session] = $this->adminWithSession();
        $other = User::factory()->admin()->create();
        $noTenant = $this->company('derivados', null);
        $stale = Identity::factory()->create(['user_id' => $other->id, 'company_id' => $noTenant->id, 'tenant_id' => self::OBJECT]);

        app(UnlinkIdentity::class)->handle($admin, $stale->id, $session->id);

        $this->assertDatabaseMissing('identities', ['id' => $stale->id]);
    }

    public function test_unlink_refuses_the_session_identity_when_the_actor_has_no_other_valid_one(): void
    {
        [$admin, $session] = $this->adminWithSession();

        $this->assertSame(UnlinkIdentity::SESSION_IDENTITY, $this->refusal(fn () => app(UnlinkIdentity::class)->handle($admin, $session->id, $session->id)));

        $this->assertDatabaseHas('identities', ['id' => $session->id]);
    }

    public function test_unlink_of_the_session_identity_is_allowed_when_the_actor_keeps_another_valid_one(): void
    {
        [$admin, $session] = $this->adminWithSession();
        Identity::factory()->create(['user_id' => $admin->id, 'company_id' => $session->company_id, 'tenant_id' => self::TENANT]);

        app(UnlinkIdentity::class)->handle($admin, $session->id, $session->id);

        $this->assertDatabaseMissing('identities', ['id' => $session->id]);
    }

    public function test_unlink_refuses_an_identity_that_no_longer_exists(): void
    {
        [$admin, $session] = $this->adminWithSession();

        $this->assertSame(UnlinkIdentity::IDENTITY_GONE, $this->refusal(fn () => app(UnlinkIdentity::class)->handle($admin, 999, $session->id)));
    }

    public function test_the_last_identity_of_a_non_admin_user_may_be_removed(): void
    {
        [$admin, $session] = $this->adminWithSession();
        $gerencia = User::factory()->gerencia()->create();
        $identity = Identity::factory()->create(['user_id' => $gerencia->id, 'company_id' => $session->company_id, 'tenant_id' => self::TENANT]);

        app(UnlinkIdentity::class)->handle($admin, $identity->id, $session->id);

        $this->assertDatabaseMissing('identities', ['id' => $identity->id]);
    }
}
