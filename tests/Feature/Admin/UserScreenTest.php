<?php

namespace Tests\Feature\Admin;

use App\Actions\ChangeUserRole;
use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Identity;
use App\Models\NotificationRecipient;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;

/**
 * The users screen: list and search, create, change role. Company is read-only (it follows the identity used to sign in).
 */
class UserScreenTest extends AdminTestCase
{
    private const HOSTILE = '<script>alert(1)</script>';

    // --- list ----------------------------------------------------------------

    public function test_the_list_shows_name_email_role_company_identities_and_whether_they_can_sign_in(): void
    {
        $admin = $this->signInAsAdmin();
        $derivados = Company::factory()->create(['slug' => 'derivados', 'name' => 'Derivados', 'tenant_id' => self::OTHER_TENANT]);
        $ana = User::factory()->for($derivados)->gerencia()->create(['name' => 'Ana Pérez', 'email' => 'ana@derivados.test']);
        Identity::factory()->create(['user_id' => $ana->id, 'company_id' => $derivados->id, 'tenant_id' => self::OTHER_TENANT]);
        Identity::factory()->create(['user_id' => $ana->id, 'company_id' => $derivados->id, 'tenant_id' => self::OBJECT]);
        $luis = User::factory()->reader()->create(['name' => 'Luis Gómez', 'email' => 'luis@segurex.test']);

        $html = $this->get(route('admin.users.index'))->assertOk()->getContent();

        foreach (['Ana Pérez', 'ana@derivados.test', 'Gerencia', 'Derivados', 'Luis Gómez', 'luis@segurex.test', 'Lector', $admin->name, 'Administrador'] as $text) {
            // Escaped like the page does: a generated name can hold an apostrophe (O'Kon), which Blade prints as &#039;.
            $this->assertStringContainsString(e($text), $html);
        }
        $this->assertStringContainsString('2 identidades', $html);
        $this->assertStringContainsString(route('admin.users.role.update', $luis->id), $html);
        $this->assertSame(2, substr_count($html, 'Puede iniciar sesión'), 'The admin and Ana can; Luis has no identity.');
        $this->assertStringContainsString('Sin acceso', $html);
    }

    public function test_the_list_shows_which_users_have_a_linked_recipient_and_what_it_means(): void
    {
        $this->signInAsAdmin();
        $ana = User::factory()->create(['name' => 'Ana Pérez', 'email' => 'ana@segurex.test']);
        User::factory()->create(['name' => 'Luis Gómez']);
        NotificationRecipient::factory()->create(['kind' => 'daily_digest', 'email' => 'ana.resumen@segurex.test', 'user_id' => $ana->id, 'active' => true]);
        NotificationRecipient::factory()->create(['kind' => 'new_app', 'email' => '<b>x</b>@y.test', 'user_id' => $ana->id, 'active' => false]);

        $html = $this->get(route('admin.users.index'))->getContent();

        $this->assertStringContainsString('ana.resumen@segurex.test', $html);
        $this->assertStringContainsString('Resumen diario', $html);
        $this->assertStringContainsString('comentar como este usuario', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;@y.test', $html);
        $this->assertSame(1, substr_count($html, 'comentar como este usuario'), 'Only Ana has linked recipients.');
    }

    public function test_array_values_do_not_break_the_create_form_after_an_error(): void
    {
        $this->signInAsAdmin();

        $this->post(route('admin.users.store'), ['name' => ['x'], 'email' => ['a@b.test'], 'role' => ['admin']])->assertSessionHasErrors();

        $this->followingRedirects()->get(route('admin.users.index'))->assertOk()->assertSee('Crear usuario');
    }

    public function test_the_company_is_shown_but_cannot_be_edited(): void
    {
        $this->signInAsAdmin();
        User::factory()->reader()->create();

        $html = $this->get(route('admin.users.index'))->getContent();

        $this->assertStringNotContainsString('name="company_id"', $html);
        $this->assertStringContainsString('sigue a la identidad', $html);
    }

    public function test_the_page_points_to_the_identities_screen_for_removing_access(): void
    {
        $this->signInAsAdmin();

        $this->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('desvincula sus identidades')
            ->assertSee(route('admin.identities.index'), false);
    }

    public function test_hostile_names_and_emails_are_escaped(): void
    {
        $this->signInAsAdmin();
        User::factory()->create(['name' => self::HOSTILE, 'email' => 'x"><img src=x onerror=alert(2)>@y.test']);

        $html = $this->get(route('admin.users.index'))->getContent();

        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_search_filters_by_name_or_email_and_treats_wildcards_literally(): void
    {
        $this->signInAsAdmin();
        User::factory()->create(['name' => 'Ana Pérez', 'email' => 'ana@segurex.test']);
        User::factory()->create(['name' => 'Luis Gómez', 'email' => 'luis@derivados.test']);
        User::factory()->create(['name' => '100% Real', 'email' => 'real@segurex.test']);

        $this->get(route('admin.users.index', ['q' => 'pérez']))->assertSee('Ana Pérez')->assertDontSee('Luis Gómez');
        $this->get(route('admin.users.index', ['q' => 'DERIVADOS']))->assertSee('Luis Gómez')->assertDontSee('Ana Pérez');
        $this->get(route('admin.users.index', ['q' => '%']))->assertSee('100% Real')->assertDontSee('Ana Pérez')->assertDontSee('Luis Gómez');
        $this->get(route('admin.users.index', ['q' => '_']))->assertDontSee('Ana Pérez');
        $this->get(route('admin.users.index', ['q' => ['x']]))->assertOk();
    }

    public function test_the_search_term_is_shown_escaped_and_nothing_found_says_so(): void
    {
        $this->signInAsAdmin();

        $html = $this->get(route('admin.users.index', ['q' => '"><script>x</script>']))->getContent();

        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('No hay usuarios que coincidan', $html);
    }

    public function test_the_list_is_capped_with_a_note(): void
    {
        $this->signInAsAdmin();
        User::factory()->count(205)->create();

        $html = $this->get(route('admin.users.index'))->getContent();

        $this->assertStringContainsString('Se muestran los primeros 200 de 206', $html);
        $this->assertSame(200, substr_count($html, 'data-user-row'));
    }

    // --- create -------------------------------------------------------------

    public function test_an_admin_creates_a_user_with_a_role_and_no_password_and_it_is_audited(): void
    {
        $admin = $this->signInAsAdmin();

        $this->post(route('admin.users.store'), ['name' => '  Ana Pérez ', 'email' => ' Ana@Segurex.TEST ', 'role' => 'owner'])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status');

        $user = User::query()->where('email', 'ana@segurex.test')->sole();
        $this->assertSame('Ana Pérez', $user->name);
        $this->assertSame(UserRole::Owner, $user->role);
        $this->assertNull($user->password);

        $entry = AuditEntry::query()->where('event', 'user_created')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertNull($entry->app_id);
    }

    public function test_every_role_can_be_chosen_on_create(): void
    {
        $this->signInAsAdmin();

        foreach (UserRole::cases() as $role) {
            $this->post(route('admin.users.store'), ['name' => 'U '.$role->value, 'email' => $role->value.'@segurex.test', 'role' => $role->value])->assertSessionHasNoErrors();
            $this->assertSame($role, User::query()->where('email', $role->value.'@segurex.test')->sole()->role);
        }
    }

    public function test_a_forged_role_is_refused_on_create(): void
    {
        $this->signInAsAdmin();
        $users = User::count();

        foreach (['superadmin', 'ADMIN', '', ['admin'], 'Admin '] as $role) {
            $this->post(route('admin.users.store'), ['name' => 'Ana', 'email' => 'ana@segurex.test', 'role' => $role])->assertSessionHasErrors('role');
        }
        $this->post(route('admin.users.store'), ['name' => 'Ana', 'email' => 'ana@segurex.test'])->assertSessionHasErrors('role');

        $this->assertSame($users, User::count());
    }

    public function test_create_ignores_company_password_and_verification_sent_in_the_form(): void
    {
        $this->signInAsAdmin();
        $company = Company::factory()->create();

        $this->post(route('admin.users.store'), [
            'name' => 'Ana', 'email' => 'ana@segurex.test', 'role' => 'reader',
            'company_id' => $company->id, 'password' => 'secret123', 'email_verified_at' => '2020-01-01', 'id' => 999,
        ])->assertSessionHasNoErrors();

        $user = User::query()->where('email', 'ana@segurex.test')->sole();
        $this->assertNull($user->company_id);
        $this->assertNull($user->password);
        $this->assertNull($user->email_verified_at);
        $this->assertNotSame(999, $user->id);
    }

    public function test_create_validates_name_and_email(): void
    {
        $this->signInAsAdmin();
        User::factory()->create(['email' => 'ana@segurex.test']);
        $users = User::count();

        $cases = [
            'name' => [['name' => '   ', 'email' => 'new@segurex.test', 'role' => 'reader'], 'name'],
            'long name' => [['name' => str_repeat('a', 256), 'email' => 'new@segurex.test', 'role' => 'reader'], 'name'],
            'array name' => [['name' => ['x'], 'email' => 'new@segurex.test', 'role' => 'reader'], 'name'],
            'email' => [['name' => 'Ana', 'email' => 'not-an-email', 'role' => 'reader'], 'email'],
            'long email' => [['name' => 'Ana', 'email' => str_repeat('a', 200).'@segurex.test', 'role' => 'reader'], 'email'],
            'taken' => [['name' => 'Otra', 'email' => 'ANA@segurex.test', 'role' => 'reader'], 'email'],
        ];
        foreach ($cases as $label => [$payload, $field]) {
            $this->post(route('admin.users.store'), $payload)->assertSessionHasErrors($field, null, 'default');
        }

        $this->assertSame($users, User::count());
    }

    public function test_the_form_keeps_what_was_typed_after_an_error_and_escapes_it(): void
    {
        $this->signInAsAdmin();

        $this->post(route('admin.users.store'), ['name' => '"><script>x</script>', 'email' => 'bad', 'role' => 'reader'])->assertRedirect();
        $html = $this->followingRedirects()->get(route('admin.users.index'))->getContent();

        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringContainsString('role="alert"', $html);
    }

    public function test_a_create_that_loses_a_unique_race_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();
        $armed = true;
        User::creating(function () use (&$armed) {
            if ($armed) {
                DB::table('users')->insert(['name' => 'Rival', 'email' => 'ana@segurex.test', 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        try {
            $this->post(route('admin.users.store'), ['name' => 'Ana', 'email' => 'ana@segurex.test', 'role' => 'reader'])
                ->assertRedirect(route('admin.users.index'))
                ->assertSessionHas('admin_error');
        } finally {
            $armed = false;
        }
    }

    // --- change role ---------------------------------------------------------

    public function test_an_admin_changes_the_role_of_another_user_and_it_is_audited(): void
    {
        $admin = $this->signInAsAdmin();
        $user = User::factory()->reader()->create();

        $this->put(route('admin.users.role.update', $user->id), ['role' => 'gerencia'])
            ->assertRedirect(route('admin.users.index').'#usuario-'.$user->id)
            ->assertSessionHas('status');

        $this->assertSame(UserRole::Gerencia, $user->fresh()->role);
        $entry = AuditEntry::query()->where('event', 'role_changed')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame(['role' => 'reader'], $entry->old_values);
        $this->assertSame(['role' => 'gerencia'], $entry->new_values);
    }

    public function test_a_settings_conflict_during_a_role_change_gets_its_own_message(): void
    {
        $this->signInAsAdmin();
        $user = User::factory()->reader()->create();
        $this->mock(ChangeUserRole::class, function (MockInterface $mock): void {
            $mock->shouldReceive('handle')->andThrow(new DomainException('conflict'));
        });

        $this->put(route('admin.users.role.update', $user->id), ['role' => 'gerencia'])
            ->assertSessionHas('admin_error', fn (string $message) => str_contains($message, 'al mismo tiempo'));

        $this->assertSame(UserRole::Reader, $user->fresh()->role);
    }

    public function test_a_forged_role_is_refused_on_change(): void
    {
        $this->signInAsAdmin();
        $user = User::factory()->reader()->create();

        foreach (['superadmin', '', ['admin'], null] as $role) {
            $this->put(route('admin.users.role.update', $user->id), ['role' => $role])
                ->assertSessionHasErrors('role', null, 'usuario-'.$user->id);
        }

        $this->assertSame(UserRole::Reader, $user->fresh()->role);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_a_forged_company_or_other_field_is_ignored_on_role_change(): void
    {
        $this->signInAsAdmin();
        $company = Company::factory()->create();
        $user = User::factory()->reader()->create(['name' => 'Ana', 'email' => 'ana@segurex.test']);

        $this->put(route('admin.users.role.update', $user->id), [
            'role' => 'owner', 'company_id' => $company->id, 'name' => 'Hacked', 'email' => 'hacked@x.test', 'password' => 'x12345678',
        ])->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame(UserRole::Owner, $user->role);
        $this->assertNull($user->company_id);
        $this->assertSame(['Ana', 'ana@segurex.test'], [$user->name, $user->email]);
    }

    public function test_an_admin_cannot_change_their_own_role_and_the_row_has_no_form(): void
    {
        $admin = $this->signInAsAdmin();
        User::factory()->admin()->create();

        $this->put(route('admin.users.role.update', $admin->id), ['role' => 'reader'])->assertSessionHas('admin_error');
        $this->assertSame(UserRole::Admin, $admin->fresh()->role);

        $html = $this->get(route('admin.users.index'))->getContent();
        $this->assertStringNotContainsString(route('admin.users.role.update', $admin->id), $html);
        $this->assertStringContainsString('No puedes cambiar tu propio rol', $html);
    }

    public function test_another_admin_can_be_demoted_while_the_actor_keeps_access(): void
    {
        // The signed-in admin is always a signable admin, so from the screen the last-admin guard can only
        // trigger in a race (its message is covered below); the rule itself is tested on the action.
        $this->signInAsAdmin();
        $other = User::factory()->admin()->create();
        Identity::factory()->create(['user_id' => $other->id, 'company_id' => $this->company->id, 'tenant_id' => self::TENANT]);

        $this->put(route('admin.users.role.update', $other->id), ['role' => 'reader'])->assertSessionHas('status');

        $this->assertSame(UserRole::Reader, $other->fresh()->role);
        $this->assertSame(1, User::query()->where('role', 'admin')->count());
    }

    public function test_a_refusal_for_lack_of_admin_access_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();
        $user = User::factory()->admin()->create();
        $this->mock(ChangeUserRole::class, function (MockInterface $mock) {
            $mock->shouldReceive('handle')->once()->andThrow(new DomainException(ChangeUserRole::ADMIN_ACCESS));
        });

        $this->put(route('admin.users.role.update', $user->id), ['role' => 'reader'])
            ->assertSessionHas('admin_error', fn (string $message) => str_contains($message, 'administrador'));
    }

    public function test_changing_the_role_of_a_user_that_no_longer_exists_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();

        $this->put(route('admin.users.role.update', 424242), ['role' => 'reader'])->assertSessionHas('admin_error');
    }

    public function test_role_changes_are_rate_limited(): void
    {
        $this->signInAsAdmin();

        for ($i = 0; $i < 30; $i++) {
            $this->put(route('admin.users.role.update', 424242), ['role' => 'reader'])->assertRedirect();
        }

        $this->put(route('admin.users.role.update', 424242), ['role' => 'reader'])->assertStatus(429);
    }
}
