<?php

namespace Tests\Feature\GestionIa;

use App\Models\Correction;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * Screens B1, B2 and B4 of Gestión IA: who may open them, what they show, the escaping of record texts and the role and
 * people writes of B4. Invented data only.
 */
class GestionIaScreensTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private function as(string $role): User
    {
        $user = User::factory()->{$role}()->create();
        $this->signIn($user);

        return $user;
    }

    private function deployment(array $attributes = []): Deployment
    {
        $app = TrackedApp::factory()->create(['name' => 'Gestor de Cartera']);

        return Deployment::factory()->for($app, 'app')->create(array_merge(['version' => 'b1c2b2e'], $attributes));
    }

    // ---- Access ---------------------------------------------------------------------------------------------------

    public function test_admin_and_gerencia_open_the_deliveries_and_others_get_403(): void
    {
        $deployment = $this->deployment();

        foreach (['admin', 'gerencia'] as $role) {
            $this->as($role);
            $this->get(route('gestion-ia.deployments.index'))->assertOk()->assertSee('Gestor de Cartera');
            $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertOk();
        }

        foreach (['owner', 'reader'] as $role) {
            $this->as($role);
            $this->get(route('gestion-ia.deployments.index'))->assertForbidden();
            $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertForbidden();
            $this->get(route('gestion-ia.roles.index'))->assertForbidden();
        }
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get(route('gestion-ia.deployments.index'))->assertRedirect(route('login'));
    }

    public function test_only_admin_opens_the_roles_and_sees_the_technical_report(): void
    {
        $deployment = $this->deployment(['technical_report' => 'Informe secreto de prueba']);

        $this->as('gerencia');
        $this->get(route('gestion-ia.roles.index'))->assertForbidden();
        $this->post(route('gestion-ia.roles.store'), ['app' => $deployment->app->code, 'name' => 'Analista'])->assertForbidden();
        $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertOk()
            ->assertDontSee('Informe técnico')->assertDontSee('Informe secreto de prueba')->assertDontSee('Roles del proyecto');

        $this->as('admin');
        $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertOk()
            ->assertSee('Informe técnico')->assertSee('Informe secreto de prueba')->assertSee('Roles del proyecto');
    }

    public function test_the_top_bar_offers_the_sections_to_admin_and_gerencia_only(): void
    {
        $this->as('admin');
        $this->get(route('home'))->assertOk()->assertSee('aria-label="Secciones"', false)->assertSee('Gestión IA');

        $this->as('reader');
        $this->get(route('home'))->assertOk()->assertDontSee('aria-label="Secciones"', false);
    }

    public function test_the_app_history_shows_gestion_ia_entries_only_to_who_may_open_gestion_ia(): void
    {
        $app = TrackedApp::factory()->create(['name' => 'Gestor de Cartera']);
        $role = ProjectRole::factory()->for($app, 'app')->create(['name' => 'Gerente de cartera']);
        ProjectRoleMember::factory()->for($role, 'role')->create(['name' => 'Laura Méndez']);

        $this->as('reader');
        $this->get(route('apps.show', $app))->assertOk()->assertDontSee('Laura Méndez')->assertDontSee('Agregó un rol del proyecto');

        $this->as('gerencia');
        $this->get(route('apps.show', $app))->assertOk()->assertSee('Laura Méndez')->assertSee('Agregó un rol del proyecto');
    }

    // ---- B1 -------------------------------------------------------------------------------------------------------

    public function test_the_list_explains_how_a_delivery_arrives_when_there_is_none(): void
    {
        $this->as('admin');

        $this->get(route('gestion-ia.deployments.index'))->assertOk()
            ->assertSee('Aún no ha llegado ninguna entrega.')
            ->assertSee('gestion-ia:token');
    }

    public function test_the_list_shows_progress_warnings_and_filters(): void
    {
        $open = $this->deployment(['summary' => 'Totales comparados con SAP']);
        DeploymentCheck::factory()->for($open)->create(['position' => 1, 'status' => 'passed']);
        DeploymentCheck::factory()->for($open)->create(['position' => 2, 'status' => 'failed']);
        $old = DeploymentCheck::factory()->for($open)->create(['position' => 3]);
        $old->forceFill(['created_at' => now()->subHours(30)])->save();
        $back = Deployment::factory()->rolledBack()->create(['summary' => 'La prueba de después falló']);
        $closed = Deployment::factory()->closed()->create(['summary' => 'Ya verificada']);

        $this->as('gerencia');

        $this->get(route('gestion-ia.deployments.index'))->assertOk()
            ->assertSee('2 de 3')
            ->assertSee('1 sin verificar hace más de 24 h')
            ->assertSee('1 falla')
            ->assertSee('Vuelta atrás')
            ->assertSee('w-[67%]', false);

        $this->get(route('gestion-ia.deployments.index', ['ver' => 'por-verificar']))->assertOk()
            ->assertSee('Totales comparados con SAP')->assertDontSee('La prueba de después falló')->assertDontSee('Ya verificada');
        $this->get(route('gestion-ia.deployments.index', ['ver' => 'vuelta-atras']))->assertOk()
            ->assertSee('La prueba de después falló')->assertDontSee('Totales comparados con SAP');
        $this->get(route('gestion-ia.deployments.index', ['ver' => 'cerradas']))->assertOk()
            ->assertSee('Ya verificada')->assertDontSee('La prueba de después falló');
        $this->get(route('gestion-ia.deployments.index', ['ver' => 'nada']))->assertOk()->assertSee('Totales comparados con SAP');
    }

    public function test_record_texts_are_printed_escaped(): void
    {
        $deployment = $this->deployment(['summary' => '<script>alert(1)</script>', 'changes' => '<b>negrita</b>']);
        DeploymentCheck::factory()->for($deployment)->create(['text' => '<img src=x onerror=alert(2)>', 'position' => 1]);

        $this->as('admin');

        $this->get(route('gestion-ia.deployments.index'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertOk()
            ->assertDontSee('<img src=x', false)->assertDontSee('<b>negrita</b>', false)
            ->assertSee('&lt;img src=x onerror=alert(2)&gt;', false);
    }

    // ---- B2 -------------------------------------------------------------------------------------------------------

    public function test_the_detail_groups_checks_by_role_and_words_every_state(): void
    {
        $deployment = $this->deployment(['qa_before' => ['tests' => 'ok', 'ci' => 'fail'], 'qa_after' => ['smoke' => 'n/a']]);
        $role = ProjectRole::factory()->for($deployment->app, 'app')->create(['name' => 'Gerente de cartera', 'key' => 'gerente']);
        DeploymentCheck::factory()->for($deployment)->create(['position' => 1, 'project_role_id' => $role->id, 'role_key' => 'gerente', 'text' => 'Abre el informe']);
        DeploymentCheck::factory()->for($deployment)->create(['position' => 2, 'role_key' => 'borrado', 'text' => 'Busca un cliente', 'status' => 'failed', 'failure_reason' => 'No aparece']);

        $this->as('admin');

        $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertOk()
            ->assertSeeInOrder(['Gerente de cartera', 'Abre el informe', 'Por verificar', 'Sin rol (borrado)', 'Busca un cliente', 'No funciona', 'No aparece'])
            ->assertSee('Pruebas: bien')->assertSee('CI: falló')->assertSee('Humo: no aplica')
            ->assertSee('1 de 2 verificadas');
    }

    public function test_an_unknown_delivery_is_a_404(): void
    {
        $this->as('admin');

        $this->get(route('gestion-ia.deployments.show', 999))->assertNotFound();
    }

    // ---- B4 -------------------------------------------------------------------------------------------------------

    public function test_the_roles_screen_offers_to_add_a_role_when_the_project_has_none(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $this->as('admin');

        $this->get(route('gestion-ia.roles.index', ['app' => 'APP-61']))->assertOk()
            ->assertSee('Gestor de Cartera aún no tiene roles.')
            ->assertSee('Añadir rol');
    }

    public function test_an_admin_adds_roles_and_only_one_is_the_approver(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-61']);
        $this->as('admin');

        $this->post(route('gestion-ia.roles.store'), ['app' => 'APP-61', 'name' => 'Gerente de cartera', 'is_approver' => '1'])
            ->assertRedirect(route('gestion-ia.roles.index', ['app' => 'APP-61']));
        $this->post(route('gestion-ia.roles.store'), ['app' => 'APP-61', 'name' => 'Jefe de cobranza', 'is_approver' => '1']);

        $roles = ProjectRole::query()->where('app_id', $app->id)->get()->keyBy('key');
        $this->assertSame(['gerente-de-cartera', 'jefe-de-cobranza'], $roles->keys()->sort()->values()->all());
        $this->assertFalse($roles['gerente-de-cartera']->is_approver);
        $this->assertTrue($roles['jefe-de-cobranza']->is_approver);

        $this->put(route('gestion-ia.roles.approver', $roles['gerente-de-cartera']->id), ['approver' => '1']);
        $this->assertSame(1, ProjectRole::query()->where('app_id', $app->id)->where('is_approver', true)->count());
        $this->assertTrue($roles['gerente-de-cartera']->refresh()->is_approver);

        $this->put(route('gestion-ia.roles.approver', $roles['gerente-de-cartera']->id), ['approver' => '0']);
        $this->assertSame(0, ProjectRole::query()->where('app_id', $app->id)->where('is_approver', true)->count());
    }

    public function test_a_repeated_role_name_is_refused_with_its_message(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-61']);
        $this->as('admin');
        $this->post(route('gestion-ia.roles.store'), ['app' => 'APP-61', 'name' => 'Analista']);

        $this->post(route('gestion-ia.roles.store'), ['app' => 'APP-61', 'name' => 'analista'])
            ->assertSessionHasErrors(['name' => 'Ya existe un rol con ese nombre en este proyecto.'], null, 'rol');
        $this->post(route('gestion-ia.roles.store'), ['app' => 'APP-61', 'name' => ''])->assertSessionHasErrors('name', null, 'rol');
        $this->assertSame(1, ProjectRole::query()->count());
    }

    public function test_an_admin_adds_and_removes_people(): void
    {
        $role = ProjectRole::factory()->create(['name' => 'Analista']);
        $this->as('admin');

        $this->post(route('gestion-ia.roles.members.store', $role->id), ['name' => 'Camila Rojas', 'email' => 'Camila.Rojas@Example.test'])
            ->assertSessionHasNoErrors();
        $this->post(route('gestion-ia.roles.members.store', $role->id), ['name' => 'Otra', 'email' => 'camila.rojas@example.test'])
            ->assertSessionHasErrors(['email' => 'Esa persona ya está en este rol.'], null, 'persona'.$role->id);
        $this->post(route('gestion-ia.roles.members.store', $role->id), ['name' => 'Sin correo', 'email' => 'no-es-correo'])
            ->assertSessionHasErrors('email', null, 'persona'.$role->id);

        $member = ProjectRoleMember::query()->sole();
        $this->assertSame('camila.rojas@example.test', $member->email);

        $this->get(route('gestion-ia.roles.index', ['app' => $role->app->code]))->assertOk()
            ->assertSee('Camila Rojas')->assertSee('camila.rojas@example.test')->assertSee('Quitar a Camila Rojas de Analista');

        $this->delete(route('gestion-ia.roles.members.destroy', [$role->id, $member->id]))->assertRedirect();
        $this->assertSame(0, ProjectRoleMember::query()->count());
    }

    public function test_a_person_is_removed_only_through_their_own_role(): void
    {
        $role = ProjectRole::factory()->create();
        $other = ProjectRole::factory()->create();
        $member = ProjectRoleMember::factory()->for($other, 'role')->create();
        $this->as('admin');

        $this->delete(route('gestion-ia.roles.members.destroy', [$role->id, $member->id]))->assertNotFound();
        $this->assertSame(1, ProjectRoleMember::query()->count());
    }

    public function test_an_admin_deletes_a_role_and_its_checks_stay_without_role(): void
    {
        $role = ProjectRole::factory()->create(['key' => 'analista']);
        $check = DeploymentCheck::factory()->create(['project_role_id' => $role->id, 'role_key' => 'analista']);
        $this->as('admin');

        $this->delete(route('gestion-ia.roles.destroy', $role->id))->assertRedirect();

        $this->assertSame(0, ProjectRole::query()->count());
        $this->assertNull($check->refresh()->project_role_id);
    }

    // ---- G2 ------------------------------------------------------------------------------------------------------

    public function test_members_of_ti_seguridad_of_the_app_also_see_the_technical_report(): void
    {
        $deployment = $this->deployment(['technical_report' => 'Informe de prueba G2']);
        $security = ProjectRole::factory()->for($deployment->app, 'app')->create(['key' => 'ti-seguridad', 'name' => 'TI y seguridad']);
        ProjectRoleMember::factory()->for($security, 'role')->create(['email' => 'seguridad@example.test']);
        $elsewhere = ProjectRole::factory()->for(TrackedApp::factory()->create(), 'app')->create(['key' => 'ti-seguridad']);
        ProjectRoleMember::factory()->for($elsewhere, 'role')->create(['email' => 'otra@example.test']);

        $user = User::factory()->gerencia()->create();
        $this->signIn($user)->forceFill(['email' => 'seguridad@example.test'])->save();
        $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertOk()->assertSee('Informe técnico')->assertSee('Informe de prueba G2');

        $other = User::factory()->gerencia()->create();
        $this->signIn($other)->forceFill(['email' => 'otra@example.test'])->save();
        $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertOk()->assertDontSee('Informe de prueba G2');
    }

    public function test_b2_shows_who_verified_a_failed_check_and_links_its_correction_and_offers_the_reset_to_admins(): void
    {
        $deployment = $this->deployment();
        $correction = Correction::factory()->create(['app_id' => $deployment->app_id]);
        $check = DeploymentCheck::factory()->for($deployment)->create([
            'status' => DeploymentCheck::STATUS_FAILED,
            'verified_at' => now(),
            'verified_by_name' => 'Laura Méndez',
            'failure_reason' => 'El total no coincide',
            'correction_id' => $correction->id,
        ]);

        $this->as('admin');
        $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertOk()
            ->assertSee('Laura Méndez')
            ->assertSee('El total no coincide')
            ->assertSee(route('apps.show', $deployment->app).'#correccion-'.$correction->id, false)
            ->assertSee(route('gestion-ia.deployments.checks.reset', ['deploymentId' => $deployment->id, 'checkId' => $check->id]), false);

        $this->as('gerencia');
        $this->get(route('gestion-ia.deployments.show', $deployment->id))->assertOk()
            ->assertSee('Laura Méndez')
            ->assertDontSee(route('gestion-ia.deployments.checks.reset', ['deploymentId' => $deployment->id, 'checkId' => $check->id]), false);
    }
}
