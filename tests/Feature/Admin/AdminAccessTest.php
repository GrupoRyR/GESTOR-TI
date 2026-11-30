<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\Setting;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may reach /admin: only the Admin role. Every route is checked for every role, and a refused write
 * must change nothing.
 */
class AdminAccessTest extends AdminTestCase
{
    /**
     * @return array<string, array{UserRole}>
     */
    public static function nonAdminRoles(): array
    {
        return [
            'gerencia' => [UserRole::Gerencia],
            'owner' => [UserRole::Owner],
            'reader' => [UserRole::Reader],
        ];
    }

    /**
     * Every admin route as [method, url], with records that exist.
     *
     * @return list<array{string, string}>
     */
    private function routes(): array
    {
        $company = Company::factory()->create(['tenant_id' => self::OTHER_TENANT]);
        $request = IdentityRequest::factory()->create(['company_id' => $company->id, 'tenant_id' => self::OTHER_TENANT]);
        $identity = Identity::factory()->create(['company_id' => $company->id, 'tenant_id' => self::OTHER_TENANT]);
        $user = User::factory()->reader()->create();
        $recipient = NotificationRecipient::factory()->create();
        $outbound = OutboundEmail::factory()->failed()->create();

        return [
            ['GET', route('admin.index', [], false)],
            ['GET', route('admin.identities.index', [], false)],
            ['POST', route('admin.identities.approve', $request->id, false)],
            ['DELETE', route('admin.identities.reject', $request->id, false)],
            ['DELETE', route('admin.identities.unlink', $identity->id, false)],
            ['GET', route('admin.companies.index', [], false)],
            ['PUT', route('admin.companies.tenant.update', $company->id, false)],
            ['GET', route('admin.users.index', [], false)],
            ['POST', route('admin.users.store', [], false)],
            ['PUT', route('admin.users.role.update', $user->id, false)],
            ['GET', route('admin.recipients.index', [], false)],
            ['POST', route('admin.recipients.store', [], false)],
            ['PUT', route('admin.recipients.active.update', $recipient->id, false)],
            ['DELETE', route('admin.recipients.destroy', $recipient->id, false)],
            ['GET', route('admin.deliveries.index', [], false)],
            ['POST', route('admin.deliveries.retry', $outbound->id, false)],
            ['PUT', route('admin.deliveries.digest-time.update', [], false)],
            ['DELETE', route('admin.deliveries.digest-time.restore', [], false)],
            ['GET', route('admin.inbound.index', [], false)],
            ['GET', route('admin.activity.index', [], false)],
        ];
    }

    public function test_guests_are_sent_to_the_login_page_on_every_admin_route(): void
    {
        foreach ($this->routes() as [$method, $url]) {
            $this->call($method, $url)->assertRedirect(route('login'));
        }

        $this->assertSame(1, IdentityRequest::count());
        $this->assertSame(1, Identity::count());
    }

    #[DataProvider('nonAdminRoles')]
    public function test_other_roles_get_403_on_every_admin_route_and_nothing_changes(UserRole $role): void
    {
        $this->signInWithRole($role);
        $routes = $this->routes();
        $users = User::count();

        foreach ($routes as [$method, $url]) {
            $this->call($method, $url, [
                'digest_time' => '03:33',
                'user_id' => User::query()->value('id'), 'tenant_id' => self::TENANT,
                'name' => 'Forged', 'email' => 'forged@segurex.test', 'role' => 'admin', 'kind' => 'new_app', 'active' => '0',
            ])->assertForbidden();
        }

        $this->assertSame(1, IdentityRequest::count());
        $this->assertSame(2, Identity::count(), 'The session identity and the one created for the routes.');
        $this->assertSame(self::OTHER_TENANT, Company::query()->where('id', '!=', $this->company->id)->value('tenant_id'));
        $this->assertSame($users, User::count());
        $this->assertSame(0, User::query()->where('email', 'forged@segurex.test')->count());
        $this->assertSame(0, User::query()->where('role', 'admin')->count(), 'Nobody was promoted.');
        $this->assertSame(1, NotificationRecipient::count());
        $this->assertSame(0, Setting::count(), 'The digest time was not changed.');
        $this->assertSame('failed', OutboundEmail::query()->value('status'), 'The failed row was not retried.');
        $this->assertTrue(NotificationRecipient::query()->value('active'));
    }

    public function test_the_admin_reaches_every_page(): void
    {
        $this->signInAsAdmin();

        foreach ($this->routes() as [$method, $url]) {
            if ($method === 'GET') {
                $this->get($url)->assertOk();
            }
        }
    }

    public function test_the_account_menu_links_to_administration_only_for_admins(): void
    {
        $this->signInAsAdmin();
        $this->get(route('home'))->assertOk()->assertSee('Administración')->assertSee(route('admin.index'), false);

        foreach (self::nonAdminRoles() as [$role]) {
            $this->signInWithRole($role);
            $this->get(route('home'))->assertOk()->assertDontSee('Administración')->assertDontSee(route('admin.index'), false);
        }
    }

    public function test_an_admin_whose_identity_became_invalid_is_signed_out_of_admin_too(): void
    {
        $this->signInAsAdmin();
        $this->company->forceFill(['tenant_id' => self::OTHER_TENANT])->save();

        $this->get(route('admin.index'))->assertRedirect(route('login'));
    }

    public function test_admin_pages_have_the_main_landmark_and_a_page_title(): void
    {
        $this->signInAsAdmin();

        foreach (['admin.index' => 'Administración', 'admin.identities.index' => 'Identidades', 'admin.companies.index' => 'Empresas y tenants', 'admin.users.index' => 'Usuarios', 'admin.recipients.index' => 'Destinatarios', 'admin.deliveries.index' => 'Envíos', 'admin.inbound.index' => 'Respuestas', 'admin.activity.index' => 'Actividad'] as $name => $title) {
            $this->get(route($name))->assertOk()
                ->assertSee('<main id="contenido"', false)
                ->assertSee('<h1', false)
                ->assertSee('<title>'.$title, false);
        }
    }
}
