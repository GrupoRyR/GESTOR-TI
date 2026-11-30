<?php

namespace Tests\Feature\Policies;

use App\Enums\UserRole;
use App\Models\TrackedApp;
use App\Models\User;
use App\Policies\TrackedAppPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TrackedAppPolicyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every ability for every role on an app the user does NOT own.
     *
     * @return array<string, array{UserRole, string, bool}>
     */
    public static function matrixOnForeignApp(): array
    {
        $matrix = [
            //            viewAny view   create update delete setPriority assignOwner comment
            'admin' => [UserRole::Admin, true, true, true, true, true, true, true, true],
            'gerencia' => [UserRole::Gerencia, true, true, true, true, false, true, false, true],
            'owner' => [UserRole::Owner, true, true, false, false, false, false, false, true],
            'reader' => [UserRole::Reader, true, true, false, false, false, false, false, true],
        ];
        $abilities = ['viewAny', 'view', 'create', 'update', 'delete', 'setPriority', 'assignOwner', 'comment'];

        $cases = [];
        foreach ($matrix as $name => [$role, $viewAny, $view, $create, $update, $delete, $setPriority, $assignOwner, $comment]) {
            $expected = [$viewAny, $view, $create, $update, $delete, $setPriority, $assignOwner, $comment];
            foreach ($abilities as $i => $ability) {
                $cases["$name can $ability"] = [$role, $ability, $expected[$i]];
            }
        }

        return $cases;
    }

    private function userWithRole(UserRole $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    /** viewAny and create are checked against the class, the rest against an instance. */
    private function allows(User $user, string $ability, TrackedApp $app): bool
    {
        $argument = in_array($ability, ['viewAny', 'create'], true) ? TrackedApp::class : $app;

        return Gate::forUser($user)->allows($ability, $argument);
    }

    #[DataProvider('matrixOnForeignApp')]
    public function test_matrix_on_an_app_the_user_does_not_own(UserRole $role, string $ability, bool $expected): void
    {
        $user = $this->userWithRole($role);
        $app = TrackedApp::factory()->create();

        $this->assertSame($expected, $this->allows($user, $ability, $app));
    }

    public function test_owner_role_can_update_only_their_own_app(): void
    {
        $owner = $this->userWithRole(UserRole::Owner);
        $own = TrackedApp::factory()->create();
        $own->forceFill(['owner_user_id' => $owner->id])->save();
        $someoneElses = TrackedApp::factory()->create();
        $someoneElses->forceFill(['owner_user_id' => $this->userWithRole(UserRole::Owner)->id])->save();

        $this->assertTrue(Gate::forUser($owner)->allows('update', $own));
        $this->assertFalse(Gate::forUser($owner)->allows('update', $someoneElses));
    }

    public function test_owner_of_an_app_still_cannot_delete_prioritize_or_reassign_it(): void
    {
        $owner = $this->userWithRole(UserRole::Owner);
        $own = TrackedApp::factory()->create();
        $own->forceFill(['owner_user_id' => $owner->id])->save();

        $this->assertTrue(Gate::forUser($owner)->allows('view', $own));
        $this->assertTrue(Gate::forUser($owner)->allows('comment', $own));
        $this->assertFalse(Gate::forUser($owner)->allows('delete', $own));
        $this->assertFalse(Gate::forUser($owner)->allows('setPriority', $own));
        $this->assertFalse(Gate::forUser($owner)->allows('assignOwner', $own));
    }

    public function test_reader_whose_id_matches_owner_user_id_is_still_denied_update(): void
    {
        $reader = $this->userWithRole(UserRole::Reader);
        $app = TrackedApp::factory()->create();
        $app->forceFill(['owner_user_id' => $reader->id])->save();

        $this->assertFalse(Gate::forUser($reader)->allows('update', $app));
    }

    public function test_admin_and_gerencia_can_update_apps_owned_by_someone_else(): void
    {
        $app = TrackedApp::factory()->create();
        $app->forceFill(['owner_user_id' => $this->userWithRole(UserRole::Owner)->id])->save();

        $this->assertTrue(Gate::forUser($this->userWithRole(UserRole::Admin))->allows('update', $app));
        $this->assertTrue(Gate::forUser($this->userWithRole(UserRole::Gerencia))->allows('update', $app));
    }

    public function test_only_admin_and_gerencia_can_set_priority(): void
    {
        $app = TrackedApp::factory()->create();

        foreach (UserRole::cases() as $role) {
            $this->assertSame(
                in_array($role, [UserRole::Admin, UserRole::Gerencia], true),
                Gate::forUser($this->userWithRole($role))->allows('setPriority', $app),
                "setPriority for {$role->value}",
            );
        }
    }

    public function test_only_admin_can_assign_an_owner(): void
    {
        $app = TrackedApp::factory()->create();

        foreach (UserRole::cases() as $role) {
            $this->assertSame(
                $role === UserRole::Admin,
                Gate::forUser($this->userWithRole($role))->allows('assignOwner', $app),
                "assignOwner for {$role->value}",
            );
        }
    }

    public function test_a_user_without_a_role_gets_nothing(): void
    {
        $app = TrackedApp::factory()->create();
        $roleless = User::factory()->create();
        $roleless->setAttribute('role', null);
        $app->forceFill(['owner_user_id' => $roleless->id])->save();

        foreach (['viewAny', 'view', 'create', 'update', 'delete', 'setPriority', 'assignOwner', 'comment'] as $ability) {
            $this->assertFalse($this->allows($roleless, $ability, $app), $ability);
        }
        $this->assertFalse(Gate::forUser($roleless)->allows('administer'));
    }

    public function test_an_unknown_role_value_gets_nothing_and_nothing_throws(): void
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['role' => 'superuser']);
        $user = User::findOrFail($user->id);
        $app = TrackedApp::factory()->create();
        $app->forceFill(['owner_user_id' => $user->id])->save();

        foreach (['viewAny', 'view', 'create', 'update', 'delete', 'setPriority', 'assignOwner', 'comment'] as $ability) {
            $this->assertFalse($this->allows($user, $ability, $app), $ability);
        }
        $this->assertFalse(Gate::forUser($user)->allows('administer'));
        $this->assertFalse($user->isAdmin());
        $this->assertFalse($user->isGerencia());
    }

    public function test_owner_role_cannot_update_an_app_that_has_no_owner(): void
    {
        $owner = $this->userWithRole(UserRole::Owner);
        $app = TrackedApp::factory()->create();
        $this->assertNull($app->fresh()->owner_user_id);

        $this->assertFalse(Gate::forUser($owner)->allows('update', $app));
    }

    public function test_guests_get_nothing(): void
    {
        $app = TrackedApp::factory()->create();

        foreach (['view', 'update', 'delete', 'setPriority', 'assignOwner', 'comment'] as $ability) {
            $this->assertFalse(Gate::allows($ability, $app), $ability);
        }
        $this->assertFalse(Gate::allows('viewAny', TrackedApp::class));
        $this->assertFalse(Gate::allows('create', TrackedApp::class));
        $this->assertFalse(Gate::allows('administer'));
    }

    public function test_administer_gate_is_for_admin_only(): void
    {
        foreach (UserRole::cases() as $role) {
            $this->assertSame(
                $role === UserRole::Admin,
                Gate::forUser($this->userWithRole($role))->allows('administer'),
                "administer for {$role->value}",
            );
        }
    }

    public function test_the_policy_is_discovered_for_tracked_apps(): void
    {
        $this->assertInstanceOf(TrackedAppPolicy::class, Gate::getPolicyFor(TrackedApp::class));
    }

    public function test_factory_role_states_set_the_matching_role(): void
    {
        $this->assertSame(UserRole::Admin, User::factory()->admin()->create()->fresh()->role);
        $this->assertSame(UserRole::Gerencia, User::factory()->gerencia()->create()->fresh()->role);
        $this->assertSame(UserRole::Owner, User::factory()->owner()->create()->fresh()->role);
        $this->assertSame(UserRole::Reader, User::factory()->reader()->create()->fresh()->role);
    }

    public function test_role_helpers_on_the_user(): void
    {
        $this->assertTrue(User::factory()->admin()->create()->isAdmin());
        $this->assertFalse(User::factory()->gerencia()->create()->isAdmin());
        $this->assertTrue(User::factory()->gerencia()->create()->isGerencia());
        $this->assertFalse(User::factory()->admin()->create()->isGerencia());
        $this->assertFalse((new User)->isAdmin());
        $this->assertFalse((new User)->isGerencia());
    }
}
