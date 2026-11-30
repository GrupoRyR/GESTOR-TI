<?php

namespace Tests\Feature\GestionIa;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Correction;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G2: the verification panel of an app (/gestion-ia/panel/{app}). Who reaches it (a member-only session or a signed-in
 * user whose identity e-mail is in a project role; admins always), what it lists, and what «Funciona» and
 * «No funciona» do: a failure creates a correction, the delivery closes when every check is verified, and a sent
 * verification is never changed from the panel. Invented data only.
 */
class GestionIaPanelTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private TrackedApp $cartera;

    private TrackedApp $otra;

    private ProjectRole $gerente;

    private ProjectRole $analista;

    private Deployment $delivery;

    private DeploymentCheck $mine;

    private DeploymentCheck $theirs;

    private Company $segurex;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Storage::fake('local');

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $this->otra = TrackedApp::factory()->create(['code' => 'APP-62', 'name' => 'Portal de proveedores']);

        $this->gerente = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera']);
        $this->analista = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'analista-cartera', 'name' => 'Analista de cartera']);
        ProjectRoleMember::factory()->for($this->gerente, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);
        ProjectRoleMember::factory()->for($this->analista, 'role')->create(['name' => 'Andrés Pineda', 'email' => 'andres@example.test']);

        $this->delivery = Deployment::factory()->for($this->cartera, 'app')->create(['version' => 'b1c2b2e', 'summary' => 'Totales comparados con SAP']);
        $this->mine = $this->check($this->delivery, $this->gerente, 1, 'Abre el informe del mes y revisa el total.');
        $this->theirs = $this->check($this->delivery, $this->analista, 2, 'Busca un cliente por NIT.');
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function check(Deployment $deployment, ProjectRole $role, int $position, string $text): DeploymentCheck
    {
        return DeploymentCheck::factory()->create([
            'deployment_id' => $deployment->id,
            'project_role_id' => $role->id,
            'role_key' => $role->key,
            'position' => $position,
            'text' => $text,
        ]);
    }

    /** A member-only session, as the Microsoft callback leaves it for a listed person without a Tracker account. */
    private function asMember(string $email = 'laura@example.test', string $name = 'Laura Méndez', ?string $objectId = null): void
    {
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => $email,
            'name' => $name,
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => $objectId ?? 'aaaaaaaa-0000-4000-8000-'.substr(md5(strtolower($email)), 0, 12),
            'started_at' => now()->getTimestamp(),
        ]]);
    }

    private function asUser(string $role, string $identityEmail): User
    {
        $user = User::factory()->{$role}()->create();
        $identity = $this->signIn($user, $this->segurex);
        $identity->forceFill(['email' => $identityEmail])->save();

        return $user;
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->image('captura.png', 40, 30);
    }

    // ---- Who reaches the panel -----------------------------------------------------------------------------------

    public function test_a_guest_sees_the_sign_in_screen_and_no_checks(): void
    {
        $this->get(route('gestion-ia.panel.show', 'APP-61'))
            ->assertOk()
            ->assertSee('Iniciar sesión')
            ->assertDontSee('Abre el informe del mes');
    }

    public function test_an_unknown_app_is_a_404(): void
    {
        $this->asMember();
        $this->get('/gestion-ia/panel/APP-999')->assertNotFound();
    }

    public function test_a_member_only_session_sees_only_the_checks_of_its_own_roles(): void
    {
        $this->asMember();

        $this->get(route('gestion-ia.panel.show', 'APP-61'))
            ->assertOk()
            ->assertSee('Laura Méndez · gerente de cartera · Gestor de Cartera')
            ->assertSee('Abre el informe del mes y revisa el total.')
            ->assertDontSee('Busca un cliente por NIT.');
    }

    public function test_the_member_e_mail_is_matched_without_regard_to_case(): void
    {
        $this->asMember('LAURA@Example.Test');

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Abre el informe del mes y revisa el total.');
    }

    public function test_a_member_only_session_cannot_open_any_other_tracker_screen(): void
    {
        $this->asMember();

        foreach (['/', '/gestion-ia', '/gestion-ia/entregas/'.$this->delivery->id, '/gestion-ia/roles', '/apps/APP-61', '/admin'] as $path) {
            $this->get($path)->assertRedirect(route('login'));
        }

        $this->post('/apps/APP-61/correcciones', ['description' => 'x'])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_member_cannot_open_the_panel_of_an_app_where_it_has_no_role(): void
    {
        $this->asMember();
        $foreign = Deployment::factory()->for($this->otra, 'app')->create();
        $role = ProjectRole::factory()->for($this->otra, 'app')->create(['key' => 'compras']);
        $check = $this->check($foreign, $role, 1, 'Revisa los pedidos.');

        $this->get(route('gestion-ia.panel.show', 'APP-62'))->assertForbidden()->assertDontSee('Revisa los pedidos.');
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-62', 'checkId' => $check->id]))->assertForbidden();
        $this->assertSame(DeploymentCheck::STATUS_PENDING, $check->fresh()->status);
    }

    public function test_a_member_cannot_verify_a_check_of_another_role_or_of_another_app_through_its_own_app(): void
    {
        $this->asMember();
        $foreign = $this->check(Deployment::factory()->for($this->otra, 'app')->create(), ProjectRole::factory()->for($this->otra, 'app')->create(), 1, 'Otra app');

        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->theirs->id]))->assertNotFound();
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $foreign->id]))->assertNotFound();

        $this->assertSame(DeploymentCheck::STATUS_PENDING, $this->theirs->fresh()->status);
        $this->assertSame(DeploymentCheck::STATUS_PENDING, $foreign->fresh()->status);
    }

    public function test_a_member_session_whose_tenant_left_the_allow_list_is_treated_as_signed_out(): void
    {
        $this->asMember();
        $this->segurex->forceFill(['tenant_id' => null])->save();

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Iniciar sesión')->assertDontSee('Abre el informe');
    }

    public function test_a_member_session_older_than_its_limit_is_treated_as_signed_out(): void
    {
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test',
            'name' => 'Laura Méndez',
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
            'started_at' => now()->subHours(13)->getTimestamp(),
        ]]);

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Iniciar sesión');
    }

    public function test_a_removed_member_loses_the_panel_at_once(): void
    {
        $this->asMember();
        ProjectRoleMember::query()->where('email', 'laura@example.test')->delete();

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertForbidden();
    }

    public function test_a_signed_in_reader_whose_identity_e_mail_is_a_member_reaches_its_checks(): void
    {
        $this->asUser('reader', 'andres@example.test');

        $this->get(route('gestion-ia.panel.show', 'APP-61'))
            ->assertOk()
            ->assertSee('Busca un cliente por NIT.')
            ->assertDontSee('Abre el informe del mes y revisa el total.');
    }

    public function test_a_signed_in_user_who_is_no_member_gets_403(): void
    {
        $this->asUser('gerencia', 'nadie@example.test');

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertForbidden();
    }

    public function test_an_admin_sees_every_check_of_the_app(): void
    {
        $this->asUser('admin', 'admin@example.test');

        $this->get(route('gestion-ia.panel.show', 'APP-61'))
            ->assertOk()
            ->assertSee('Abre el informe del mes y revisa el total.')
            ->assertSee('Busca un cliente por NIT.');
    }

    public function test_closed_and_rolled_back_deliveries_are_not_listed(): void
    {
        $closed = Deployment::factory()->for($this->cartera, 'app')->closed()->create();
        $this->check($closed, $this->gerente, 1, 'Prueba de una entrega cerrada');
        $this->asMember();

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertDontSee('Prueba de una entrega cerrada');
    }

    public function test_record_texts_are_escaped_in_the_panel(): void
    {
        $this->mine->forceFill(['text' => '<script>alert(1)</script> Revisa'])->save();
        $this->asMember();

        $this->get(route('gestion-ia.panel.show', 'APP-61'))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Revisa', false);
    }

    public function test_the_status_endpoint_tells_whether_a_session_exists_and_the_pending_count(): void
    {
        $this->getJson(route('gestion-ia.panel.status', 'APP-61'))->assertOk()->assertExactJson(['signed_in' => false, 'pending' => null]);

        $this->asMember();
        $this->getJson(route('gestion-ia.panel.status', 'APP-61'))->assertOk()->assertExactJson(['signed_in' => true, 'pending' => 1]);
    }

    // ---- «Funciona» ----------------------------------------------------------------------------------------------

    public function test_funciona_marks_the_check_passed_with_who_and_when_and_audits_it(): void
    {
        $this->asMember();

        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->mine->id]))
            ->assertRedirect();

        $check = $this->mine->fresh();
        $this->assertSame(DeploymentCheck::STATUS_PASSED, $check->status);
        $this->assertNotNull($check->verified_at);
        $this->assertNull($check->verified_by);
        $this->assertSame('Laura Méndez', $check->verified_by_name);
        $this->assertNotNull($check->verified_by_member_id);

        $entry = AuditEntry::query()->where('auditable_type', $check->getMorphClass())->where('event', 'passed')->sole();
        $this->assertSame($this->cartera->id, (int) $entry->app_id);
        $this->assertSame('Laura Méndez (Gestión IA)', $entry->actor_label);
        $this->assertNull($entry->user_id);
    }

    public function test_a_signed_in_member_is_recorded_as_the_user_who_verified(): void
    {
        $user = $this->asUser('reader', 'andres@example.test');

        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->theirs->id]))->assertRedirect();

        $check = $this->theirs->fresh();
        $this->assertSame($user->id, (int) $check->verified_by);
        $this->assertSame(DeploymentCheck::STATUS_PASSED, $check->status);
        $this->assertSame($user->id, (int) AuditEntry::query()->where('event', 'passed')->sole()->user_id);
    }

    public function test_a_sent_verification_cannot_be_changed_from_the_panel(): void
    {
        $this->asMember();
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->mine->id]));
        $verifiedAt = $this->mine->fresh()->verified_at;

        $this->post(route('gestion-ia.panel.checks.fail', ['app' => 'APP-61', 'checkId' => $this->mine->id]), [
            'reason' => 'Cambio de opinión',
            'image' => $this->image(),
        ])->assertRedirect()->assertSessionHas('panel_status');

        $check = $this->mine->fresh();
        $this->assertSame(DeploymentCheck::STATUS_PASSED, $check->status);
        $this->assertEquals($verifiedAt, $check->verified_at);
        $this->assertSame(0, Correction::count());
    }

    // ---- «No funciona» -------------------------------------------------------------------------------------------

    public function test_no_funciona_needs_a_reason_and_a_screenshot(): void
    {
        $this->asMember();
        $url = route('gestion-ia.panel.checks.fail', ['app' => 'APP-61', 'checkId' => $this->mine->id]);

        $this->post($url, ['image' => $this->image()])->assertSessionHasErrors('reason');
        $this->post($url, ['reason' => 'El total no coincide'])->assertSessionHasErrors('image');
        $this->post($url, ['reason' => str_repeat('a', 1001), 'image' => $this->image()])->assertSessionHasErrors('reason');
        $this->post($url, [
            'reason' => 'El total no coincide',
            'image' => UploadedFile::fake()->create('nota.svg', 3, 'image/svg+xml'),
        ])->assertSessionHasErrors('image');
        $this->post($url, [
            'reason' => 'El total no coincide',
            'image' => UploadedFile::fake()->image('grande.png')->size(5 * 1024 + 1),
        ])->assertSessionHasErrors('image');

        $this->assertSame(DeploymentCheck::STATUS_PENDING, $this->mine->fresh()->status);
        $this->assertSame(0, Correction::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_no_funciona_creates_a_correction_in_the_app_and_links_it(): void
    {
        $this->asMember();

        $this->post(route('gestion-ia.panel.checks.fail', ['app' => 'APP-61', 'checkId' => $this->mine->id]), [
            'reason' => 'El total dice 1.240 y SAP dice 1.236.',
            'image' => $this->image(),
        ])->assertRedirect();

        $check = $this->mine->fresh();
        $this->assertSame(DeploymentCheck::STATUS_FAILED, $check->status);
        $this->assertSame('El total dice 1.240 y SAP dice 1.236.', $check->failure_reason);

        $correction = Correction::sole();
        $this->assertSame($correction->id, (int) $check->correction_id);
        $this->assertSame($this->cartera->id, (int) $correction->app_id);
        $this->assertSame(Correction::KIND_CORRECTION, $correction->kind);
        $this->assertSame(Correction::STAGE_NOT_STARTED, $correction->stage);
        $this->assertSame(Correction::STATUS_PENDING, $correction->status);
        $this->assertStringContainsString('No funciona: Abre el informe del mes y revisa el total.', $correction->description);
        $this->assertStringContainsString('El total dice 1.240 y SAP dice 1.236.', $correction->description);
        $this->assertSame('image/png', $correction->image_mime);
        Storage::disk('local')->assertExists($correction->image_path);

        $this->assertTrue(AuditEntry::query()->where('auditable_type', $correction->getMorphClass())->where('event', 'created')
            ->where('actor_label', 'Laura Méndez (Gestión IA)')->exists());
        $this->assertTrue(AuditEntry::query()->where('auditable_type', $check->getMorphClass())->where('event', 'failed')->exists());
    }

    public function test_a_full_app_refuses_the_failure_and_keeps_no_file(): void
    {
        Correction::factory()->count(200)->create(['app_id' => $this->cartera->id]);
        $this->asMember();

        $this->post(route('gestion-ia.panel.checks.fail', ['app' => 'APP-61', 'checkId' => $this->mine->id]), [
            'reason' => 'No coincide',
            'image' => $this->image(),
        ])->assertSessionHasErrors('reason');

        $this->assertSame(DeploymentCheck::STATUS_PENDING, $this->mine->fresh()->status);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    // ---- Closing the delivery ------------------------------------------------------------------------------------

    public function test_the_delivery_closes_when_every_check_is_verified(): void
    {
        $this->asMember();
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->mine->id]));
        $this->assertSame(Deployment::STATUS_OPEN, $this->delivery->fresh()->status);

        $this->asMember('andres@example.test', 'Andrés Pineda');
        $this->post(route('gestion-ia.panel.checks.fail', ['app' => 'APP-61', 'checkId' => $this->theirs->id]), [
            'reason' => 'No encuentra el NIT',
            'image' => $this->image(),
        ]);

        $delivery = $this->delivery->fresh();
        $this->assertSame(Deployment::STATUS_CLOSED, $delivery->status);
        $this->assertNotNull($delivery->closed_at);
        $this->assertTrue(AuditEntry::query()->where('auditable_type', $delivery->getMorphClass())->where('event', 'closed')->exists());
    }

    public function test_a_check_of_a_closed_delivery_cannot_be_verified(): void
    {
        $this->delivery->forceFill(['status' => Deployment::STATUS_CLOSED, 'closed_at' => now()])->save();
        $this->asMember();

        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->mine->id]))->assertNotFound();
        $this->assertSame(DeploymentCheck::STATUS_PENDING, $this->mine->fresh()->status);
    }

    // ---- The admin's change (B2) ---------------------------------------------------------------------------------

    public function test_only_an_admin_puts_a_verified_check_back_to_pending_and_the_delivery_reopens(): void
    {
        $this->asMember();
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->mine->id]));
        $this->asMember('andres@example.test', 'Andrés Pineda');
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->theirs->id]));
        $this->assertSame(Deployment::STATUS_CLOSED, $this->delivery->fresh()->status);

        $url = route('gestion-ia.deployments.checks.reset', ['deploymentId' => $this->delivery->id, 'checkId' => $this->mine->id]);

        $this->asUser('gerencia', 'gerencia@example.test');
        $this->put($url)->assertForbidden();

        $this->asUser('admin', 'admin@example.test');
        $this->put($url)->assertRedirect();

        $check = $this->mine->fresh();
        $this->assertSame(DeploymentCheck::STATUS_PENDING, $check->status);
        $this->assertNull($check->verified_at);
        $this->assertNull($check->verified_by_name);
        $delivery = $this->delivery->fresh();
        $this->assertSame(Deployment::STATUS_OPEN, $delivery->status);
        $this->assertNull($delivery->closed_at);
        $this->assertTrue(AuditEntry::query()->where('event', 'reset')->exists());
    }

    public function test_a_member_only_session_cannot_reset_a_check(): void
    {
        $this->asMember();

        $this->put(route('gestion-ia.deployments.checks.reset', ['deploymentId' => $this->delivery->id, 'checkId' => $this->mine->id]))
            ->assertRedirect(route('login'));
    }

    // ---- Security review fixes ------------------------------------------------------------------------------------

    public function test_a_member_row_is_bound_to_the_first_microsoft_account_that_uses_it(): void
    {
        $this->asMember(objectId: 'aaaaaaaa-1111-4111-8111-111111111111');
        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Abre el informe del mes y revisa el total.');

        $member = ProjectRoleMember::query()->where('email', 'laura@example.test')->sole();
        $this->assertSame('aaaaaaaa-1111-4111-8111-111111111111', $member->object_id);
        $this->assertSame($this->segurex->tenant_id, $member->tenant_id);

        // Another account whose e-mail claim says the same address is not that member.
        $this->asMember(objectId: 'bbbbbbbb-2222-4222-8222-222222222222');
        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertForbidden();
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $this->mine->id]))->assertForbidden();
        $this->assertSame(DeploymentCheck::STATUS_PENDING, $this->mine->fresh()->status);
    }

    public function test_a_signed_in_user_is_bound_the_same_way_by_its_identity(): void
    {
        ProjectRoleMember::query()->where('email', 'andres@example.test')->update(['tenant_id' => $this->segurex->tenant_id, 'object_id' => 'cccccccc-3333-4333-8333-333333333333']);
        $this->asUser('reader', 'andres@example.test');

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertForbidden();
    }

    public function test_a_member_session_without_an_account_id_counts_as_signed_out(): void
    {
        $this->withSession([PanelViewer::SESSION_KEY => ['email' => 'laura@example.test', 'name' => 'Laura', 'tenant_id' => $this->segurex->tenant_id, 'started_at' => now()->getTimestamp()]]);

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Iniciar sesión');
    }

    public function test_a_member_only_session_can_sign_out_from_the_panel(): void
    {
        $this->asMember();
        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee(route('gestion-ia.panel.sign-out', 'APP-61'), false);

        $this->post(route('gestion-ia.panel.sign-out', 'APP-61'))->assertRedirect(route('gestion-ia.panel.show', 'APP-61'));
        $this->assertNull(session(PanelViewer::SESSION_KEY));
        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Iniciar sesión');
    }

    public function test_a_user_whose_identity_became_invalid_does_not_fall_back_to_an_old_member_key(): void
    {
        $user = User::factory()->reader()->create();
        $identity = $this->signIn($user, $this->segurex);
        $this->withSession([
            'identity_id' => $identity->id,
            PanelViewer::SESSION_KEY => ['email' => 'laura@example.test', 'name' => 'Laura', 'tenant_id' => $this->segurex->tenant_id,
                'object_id' => 'aaaaaaaa-1111-4111-8111-111111111111', 'started_at' => now()->getTimestamp()],
        ]);
        $identity->delete();

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Iniciar sesión')->assertDontSee('Abre el informe');
    }

    public function test_the_first_use_binds_every_row_of_the_person_in_every_app_at_once(): void
    {
        $otherRole = ProjectRole::factory()->for($this->otra, 'app')->create(['key' => 'compras']);
        ProjectRoleMember::factory()->for($otherRole, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);

        $this->asMember(objectId: 'aaaaaaaa-1111-4111-8111-111111111111');
        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk();

        $this->assertSame(['aaaaaaaa-1111-4111-8111-111111111111'], ProjectRoleMember::query()->where('email', 'laura@example.test')->pluck('object_id')->unique()->values()->all());

        // Another account claiming the same e-mail cannot take the row of the app the person has not opened yet.
        $this->asMember(objectId: 'bbbbbbbb-2222-4222-8222-222222222222');
        $this->get(route('gestion-ia.panel.show', 'APP-62'))->assertForbidden();
    }
}
