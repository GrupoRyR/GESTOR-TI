<?php

namespace Tests\Feature\Admin;

use App\Actions\ChangeUserRole;
use App\Actions\CreateUser;
use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Identity;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\GestionIa\Owner;
use App\Support\Settings;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The rules shared by users:create-admin and the users screen.
 */
class UserActionsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-4111-8111-111111111111';

    private function refusal(callable $callback): string
    {
        try {
            $callback();
        } catch (DomainException $e) {
            return $e->getMessage();
        }

        $this->fail('Expected the action to refuse.');
    }

    private function signableAdmin(?Company $company = null): User
    {
        $company ??= Company::query()->where('tenant_id', self::TENANT)->first()
            ?? Company::factory()->create(['tenant_id' => self::TENANT]);
        $admin = User::factory()->admin()->create();
        Identity::factory()->create(['user_id' => $admin->id, 'company_id' => $company->id, 'tenant_id' => $company->tenant_id]);

        return $admin;
    }

    // --- CreateUser ------------------------------------------------------

    /**
     * @return array<string, array{UserRole}>
     */
    public static function roles(): array
    {
        return array_combine(
            array_map(fn (UserRole $role) => $role->value, UserRole::cases()),
            array_map(fn (UserRole $role) => [$role], UserRole::cases()),
        );
    }

    #[DataProvider('roles')]
    public function test_create_stores_the_user_with_the_given_role_and_no_password(UserRole $role): void
    {
        $user = app(CreateUser::class)->handle('  Ana Pérez ', '  Ana@Segurex.TEST ', $role);

        $stored = User::query()->findOrFail($user->id);
        $this->assertSame('Ana Pérez', $stored->name);
        $this->assertSame('ana@segurex.test', $stored->email);
        $this->assertSame($role, $stored->role);
        $this->assertNull($stored->password, 'Sign-in is Microsoft only: no local password.');
        $this->assertNull($stored->company_id);
    }

    public function test_create_records_who_created_whom_with_the_role(): void
    {
        $admin = User::factory()->admin()->create();

        $user = AuditContext::using('web', $admin, fn () => app(CreateUser::class)->handle('Ana', 'ana@segurex.test', UserRole::Gerencia));

        $entry = AuditEntry::sole();
        $this->assertSame('user_created', $entry->event);
        $this->assertSame((new User)->getMorphClass(), $entry->auditable_type);
        $this->assertSame($user->id, $entry->auditable_id);
        $this->assertNull($entry->app_id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertSame(['name' => 'Ana', 'email' => 'ana@segurex.test', 'role' => 'gerencia'], $entry->new_values);
    }

    public function test_create_refuses_an_empty_name_and_an_invalid_or_long_email(): void
    {
        $this->assertSame(CreateUser::INVALID_NAME, $this->refusal(fn () => app(CreateUser::class)->handle('   ', 'ana@segurex.test', UserRole::Reader)));
        $this->assertSame(CreateUser::INVALID_EMAIL, $this->refusal(fn () => app(CreateUser::class)->handle('Ana', 'not-an-email', UserRole::Reader)));
        $this->assertSame(CreateUser::INVALID_EMAIL, $this->refusal(fn () => app(CreateUser::class)->handle('Ana', str_repeat('a', 200).'@segurex.test', UserRole::Reader)));

        $this->assertSame(0, User::count());
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_create_refuses_an_e_mail_that_exists_ignoring_case(): void
    {
        User::factory()->create(['email' => 'ana@segurex.test']);

        $this->assertSame(CreateUser::EMAIL_TAKEN, $this->refusal(fn () => app(CreateUser::class)->handle('Otra Ana', 'ANA@segurex.test', UserRole::Reader)));

        $this->assertSame(1, User::count());
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_create_refuses_an_e_mail_stored_with_other_casing(): void
    {
        // A row written before e-mails were lower-cased: SQLite's unique index would not see the clash.
        User::factory()->create(['email' => 'Ana@Segurex.test']);

        $this->assertSame(CreateUser::EMAIL_TAKEN, $this->refusal(fn () => app(CreateUser::class)->handle('Otra', 'ana@segurex.test', UserRole::Reader)));
    }

    public function test_create_turns_a_unique_key_race_into_a_refusal(): void
    {
        $armed = true;
        User::creating(function () use (&$armed) {
            if ($armed) {
                DB::table('users')->insert(['name' => 'Rival', 'email' => 'ana@segurex.test', 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        try {
            $this->assertSame(CreateUser::EMAIL_TAKEN, $this->refusal(fn () => app(CreateUser::class)->handle('Ana', 'ana@segurex.test', UserRole::Reader)));
        } finally {
            $armed = false;
        }

        $this->assertSame(0, AuditEntry::count());
    }

    // --- ChangeUserRole --------------------------------------------------

    public function test_a_role_change_is_stored_and_audited_with_both_values(): void
    {
        $actor = $this->signableAdmin();
        $user = User::factory()->reader()->create();

        AuditContext::using('web', $actor, fn () => app(ChangeUserRole::class)->handle($user, UserRole::Gerencia, $actor));

        $this->assertSame(UserRole::Gerencia, $user->fresh()->role);
        $entry = AuditEntry::sole();
        $this->assertSame('role_changed', $entry->event);
        $this->assertSame((new User)->getMorphClass(), $entry->auditable_type);
        $this->assertSame($user->id, $entry->auditable_id);
        $this->assertNull($entry->app_id);
        $this->assertSame($actor->id, $entry->user_id);
        $this->assertSame(['role' => 'reader'], $entry->old_values);
        $this->assertSame(['role' => 'gerencia'], $entry->new_values);
    }

    public function test_the_same_role_changes_and_records_nothing(): void
    {
        $actor = $this->signableAdmin();
        $user = User::factory()->reader()->create();

        app(ChangeUserRole::class)->handle($user, UserRole::Reader, $actor);

        $this->assertSame(0, AuditEntry::count());
    }

    public function test_a_stored_role_that_is_not_a_role_can_be_replaced(): void
    {
        $actor = $this->signableAdmin();
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['role' => 'legacy']);

        app(ChangeUserRole::class)->handle($user, UserRole::Reader, $actor);

        $this->assertSame(['role' => 'legacy'], AuditEntry::sole()->old_values);
        $this->assertSame(UserRole::Reader, $user->fresh()->role);
    }

    public function test_an_actor_cannot_change_their_own_role(): void
    {
        $actor = $this->signableAdmin();
        $this->signableAdmin();

        $this->assertSame(ChangeUserRole::SELF_ROLE, $this->refusal(fn () => app(ChangeUserRole::class)->handle($actor, UserRole::Reader, $actor)));

        $this->assertSame(UserRole::Admin, $actor->fresh()->role);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_the_only_admin_who_can_sign_in_cannot_be_demoted(): void
    {
        $actor = User::factory()->gerencia()->create();
        $signable = $this->signableAdmin();
        // An admin without a valid identity does not count.
        $unsignable = User::factory()->admin()->create();

        $this->assertSame(ChangeUserRole::ADMIN_ACCESS, $this->refusal(fn () => app(ChangeUserRole::class)->handle($signable, UserRole::Reader, $actor)));

        $this->assertSame(UserRole::Admin, $signable->fresh()->role);
        $this->assertSame(0, AuditEntry::count());

        // Demoting the one who cannot sign in anyway loses nothing.
        app(ChangeUserRole::class)->handle($unsignable, UserRole::Reader, $actor);
        $this->assertSame(UserRole::Reader, $unsignable->fresh()->role);
    }

    public function test_an_admin_whose_identity_is_invalid_does_not_count_as_signable(): void
    {
        $actor = User::factory()->gerencia()->create();
        $signable = $this->signableAdmin();
        $noTenant = Company::factory()->create(['tenant_id' => null]);
        $stale = User::factory()->admin()->create();
        Identity::factory()->create(['user_id' => $stale->id, 'company_id' => $noTenant->id, 'tenant_id' => self::TENANT]);

        $this->assertSame(ChangeUserRole::ADMIN_ACCESS, $this->refusal(fn () => app(ChangeUserRole::class)->handle($signable, UserRole::Owner, $actor)));
    }

    public function test_one_of_two_signable_admins_can_be_demoted(): void
    {
        $actor = $this->signableAdmin();
        $other = $this->signableAdmin();

        app(ChangeUserRole::class)->handle($other, UserRole::Gerencia, $actor);

        $this->assertSame(UserRole::Gerencia, $other->fresh()->role);
    }

    public function test_promoting_is_always_allowed_even_when_nobody_can_sign_in_yet(): void
    {
        $user = User::factory()->reader()->create();

        app(ChangeUserRole::class)->handle($user, UserRole::Admin, null);

        $this->assertSame(UserRole::Admin, $user->fresh()->role);
        $this->assertSame('console', AuditEntry::sole()->channel);
    }

    public function test_demoting_when_no_admin_can_sign_in_anyway_is_allowed(): void
    {
        $admin = User::factory()->admin()->create();

        app(ChangeUserRole::class)->handle($admin, UserRole::Reader, null);

        $this->assertSame(UserRole::Reader, $admin->fresh()->role);
    }

    public function test_a_user_that_no_longer_exists_is_refused(): void
    {
        $user = User::factory()->reader()->create();
        $user->delete();

        $this->assertSame(ChangeUserRole::USER_GONE, $this->refusal(fn () => app(ChangeUserRole::class)->handle($user, UserRole::Admin, null)));
    }

    // --- The Gestión IA owner (G4b) --------------------------------------

    private function makeOwner(User $user): void
    {
        DB::table('settings')->insert(['key' => Settings::GESTION_IA_OWNER, 'value' => (string) $user->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_demoting_the_owner_clears_the_owner_and_audits_it(): void
    {
        $actor = $this->signableAdmin();
        $owner = $this->signableAdmin();
        $this->makeOwner($owner);

        AuditContext::using('web', $actor, fn () => app(ChangeUserRole::class)->handle($owner, UserRole::Gerencia, $actor));

        $this->assertNull(Owner::id());
        $entry = AuditEntry::query()->where('event', 'setting_changed')->sole();
        $this->assertSame(['key' => Settings::GESTION_IA_OWNER, 'value' => (string) $owner->id], $entry->old_values);
        $this->assertSame(['key' => Settings::GESTION_IA_OWNER, 'value' => null], $entry->new_values);
        $this->assertSame($actor->id, $entry->user_id);
        $this->assertSame(1, AuditEntry::query()->where('event', 'role_changed')->count());

        // Promoting them again does not make them the owner again.
        AuditContext::using('web', $actor, fn () => app(ChangeUserRole::class)->handle($owner, UserRole::Admin, $actor));
        $this->assertSame(UserRole::Admin, $owner->fresh()->role);
        $this->assertNull(Owner::id());
    }

    public function test_demoting_another_admin_keeps_the_owner(): void
    {
        $actor = $this->signableAdmin();
        $owner = $this->signableAdmin();
        $other = $this->signableAdmin();
        $this->makeOwner($owner);

        app(ChangeUserRole::class)->handle($other, UserRole::Reader, $actor);

        $this->assertSame($owner->id, Owner::id());
        $this->assertSame(0, AuditEntry::query()->where('event', 'setting_changed')->count());
    }

    public function test_a_refused_demotion_keeps_the_owner(): void
    {
        $actor = User::factory()->gerencia()->create();
        $owner = $this->signableAdmin();
        $this->makeOwner($owner);

        $this->assertSame(ChangeUserRole::ADMIN_ACCESS, $this->refusal(fn () => app(ChangeUserRole::class)->handle($owner, UserRole::Reader, $actor)));

        $this->assertSame($owner->id, Owner::id());
        $this->assertSame(0, AuditEntry::count());
    }
}
