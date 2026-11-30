<?php

namespace Tests\Feature\GestionIa;

use App\Models\AppRequest;
use App\Models\AppRequestMessage;
use App\Models\AuditEntry;
use App\Models\Company;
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
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G3: requests and improvements from the panel (A3 «Proponer mejora», A4 «Nueva solicitud», A5 «Mis solicitudes») and the
 * area approver's «Por aprobar». Who may file, see, answer, approve and reject; a person reaches only their own requests
 * of the app (IDOR); texts are escaped; the screenshot is optional and private. Invented data only.
 */
class GestionIaPanelRequestsTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private TrackedApp $cartera;

    private TrackedApp $otra;

    private ProjectRole $gerente;

    private ProjectRole $analista;

    private DeploymentCheck $analystCheck;

    private DeploymentCheck $managerCheck;

    private Company $segurex;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Storage::fake('local');

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $this->otra = TrackedApp::factory()->create(['code' => 'APP-62', 'name' => 'Portal de proveedores']);
        $this->gerente = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera', 'is_approver' => true]);
        $this->analista = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'analista-cartera', 'name' => 'Analista de cartera']);
        ProjectRoleMember::factory()->for($this->gerente, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);
        ProjectRoleMember::factory()->for($this->analista, 'role')->create(['name' => 'Andrés Pineda', 'email' => 'andres@example.test']);
        ProjectRoleMember::factory()->for($this->analista, 'role')->create(['name' => 'Sara Gil', 'email' => 'sara@example.test']);

        $delivery = Deployment::factory()->for($this->cartera, 'app')->create(['version' => 'b1c2b2e']);
        $this->managerCheck = DeploymentCheck::factory()->create(['deployment_id' => $delivery->id, 'project_role_id' => $this->gerente->id, 'role_key' => 'gerente-cartera', 'position' => 1, 'text' => 'Revisa el total del mes.']);
        $this->analystCheck = DeploymentCheck::factory()->create(['deployment_id' => $delivery->id, 'project_role_id' => $this->analista->id, 'role_key' => 'analista-cartera', 'position' => 2, 'text' => 'Filtra el informe por asesor.']);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function objectId(string $email): string
    {
        return 'aaaaaaaa-0000-4000-8000-'.substr(md5(strtolower($email)), 0, 12);
    }

    private function asMember(string $email = 'andres@example.test', string $name = 'Andrés Pineda'): void
    {
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => $email,
            'name' => $name,
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => $this->objectId($email),
            'started_at' => now()->getTimestamp(),
        ]]);
    }

    /** @param array<string, mixed> $extra */
    private function file(array $extra = []): TestResponse
    {
        return $this->post(route('gestion-ia.panel.requests.store', 'APP-61'), $extra + [
            'title' => 'Aviso cuando un cliente pasa a más de 90 días',
            'need' => 'Que la app me avise cuando un cliente pasa a más de 90 días.',
            'purpose' => 'Para llamar al cliente esa misma semana.',
        ]);
    }

    /** A request of someone else (or of this person, with $email), stored directly. */
    private function stored(string $status, string $email = 'sara@example.test', ?TrackedApp $app = null, array $extra = []): AppRequest
    {
        return AppRequest::factory()->for($app ?? $this->cartera, 'app')->create($extra + [
            'status' => $status,
            'requester_name' => 'Persona',
            'requester_tenant_id' => $this->segurex->tenant_id,
            'requester_object_id' => $this->objectId($email),
            'title' => 'Solicitud de '.$email,
        ]);
    }

    // ---- Filing ----------------------------------------------------------------------------------------------------

    public function test_a_guest_sees_the_sign_in_screen(): void
    {
        $this->get(route('gestion-ia.panel.requests.index', 'APP-61'))->assertOk()->assertSee('Iniciar sesión');
        $this->get(route('gestion-ia.panel.requests.create', 'APP-61'))->assertOk()->assertSee('Iniciar sesión');
    }

    public function test_a_guest_cannot_file(): void
    {
        $this->file()->assertForbidden();
        $this->assertSame(0, AppRequest::query()->count());
    }

    public function test_a_person_outside_the_app_roles_cannot_file(): void
    {
        $this->asMember('nadie@example.test', 'Nadie');
        $this->get(route('gestion-ia.panel.requests.create', 'APP-61'))->assertForbidden();
        $this->file()->assertForbidden();
        $this->assertSame(0, AppRequest::query()->count());
    }

    public function test_a_member_files_a_request_that_waits_for_the_approver(): void
    {
        $this->asMember();
        $this->get(route('gestion-ia.panel.requests.create', 'APP-61'))->assertOk()
            ->assertSee('Nueva solicitud para Gestor de Cartera')
            ->assertSee('La revisa tu aprobador: gerente de cartera.');

        $response = $this->file();

        $request = AppRequest::query()->sole();
        $response->assertRedirect(route('gestion-ia.panel.requests.show', ['app' => 'APP-61', 'ref' => $request->ref]));
        $this->assertMatchesRegularExpression(AppRequest::REF_PATTERN, $request->ref);
        $this->assertSame(AppRequest::KIND_REQUEST, $request->kind);
        $this->assertSame(AppRequest::STATUS_TO_APPROVE, $request->status);
        $this->assertSame('Andrés Pineda', $request->requester_name);
        $this->assertSame('analista-cartera', $request->requester_role_key);
        $this->assertSame($this->objectId('andres@example.test'), $request->requester_object_id);
        $this->assertNull($request->requester_user_id);
        $this->assertNull($request->approved_at);
        $this->assertNull($request->image_path);

        $labels = AuditEntry::query()->where('auditable_type', $request->getMorphClass())->pluck('actor_label')->unique()->all();
        $this->assertSame(['Andrés Pineda (Gestión IA)'], $labels);
        $this->assertSame(['filed', 'moved'], AuditEntry::query()->where('auditable_type', $request->getMorphClass())->orderBy('id')->pluck('event')->all());
    }

    public function test_the_approver_files_a_request_that_starts_approved(): void
    {
        $this->asMember('laura@example.test', 'Laura Méndez');
        $this->get(route('gestion-ia.panel.requests.create', 'APP-61'))
            ->assertSee('Eres el aprobador de esta app: tu solicitud va aprobada y pasa directo a estudio.');

        $this->file();

        $request = AppRequest::query()->sole();
        $this->assertSame(AppRequest::STATUS_STUDY, $request->status);
        $this->assertSame('gerente-cartera', $request->requester_role_key);
        $this->assertSame('Laura Méndez', $request->approved_by_name);
        $this->assertNotNull($request->approved_at);
    }

    public function test_an_improvement_is_linked_to_a_check_of_the_person(): void
    {
        $this->asMember();
        $this->get(route('gestion-ia.panel.requests.create', ['app' => 'APP-61', 'prueba' => $this->analystCheck->id]))
            ->assertOk()->assertSee('Proponer mejora')->assertSee('Filtra el informe por asesor.');

        $this->file(['check_id' => $this->analystCheck->id]);

        $request = AppRequest::query()->sole();
        $this->assertSame(AppRequest::KIND_IMPROVEMENT, $request->kind);
        $this->assertSame($this->analystCheck->id, (int) $request->deployment_check_id);
        $this->assertSame('Filtra el informe por asesor.', $request->check_text);
    }

    public function test_an_improvement_cannot_name_a_check_of_another_role_or_app(): void
    {
        $foreign = DeploymentCheck::factory()->create([
            'deployment_id' => Deployment::factory()->for($this->otra, 'app')->create()->id,
            'project_role_id' => null, 'role_key' => 'otro', 'position' => 1,
        ]);
        $this->asMember();

        $this->get(route('gestion-ia.panel.requests.create', ['app' => 'APP-61', 'prueba' => $this->managerCheck->id]))->assertNotFound();
        $this->file(['check_id' => $this->managerCheck->id])->assertNotFound();
        $this->file(['check_id' => $foreign->id])->assertNotFound();
        $this->assertSame(0, AppRequest::query()->count());
    }

    public function test_title_need_and_purpose_are_required_and_limited(): void
    {
        $this->asMember();

        $this->file(['title' => '', 'need' => '', 'purpose' => ''])->assertSessionHasErrors(['title', 'need', 'purpose']);
        $this->file(['title' => str_repeat('a', 121)])->assertSessionHasErrors('title');
        $this->file(['need' => str_repeat('a', 2001)])->assertSessionHasErrors('need');
        $this->file(['purpose' => str_repeat('a', 2001)])->assertSessionHasErrors('purpose');
        $this->assertSame(0, AppRequest::query()->count());
    }

    public function test_the_screenshot_is_optional_validated_and_private(): void
    {
        $this->asMember();

        $this->file(['image' => UploadedFile::fake()->create('nota.txt', 2, 'text/plain')])->assertSessionHasErrors('image');
        $this->file(['image' => UploadedFile::fake()->image('grande.png')->size(6000)])->assertSessionHasErrors('image');
        $this->assertSame(0, AppRequest::query()->count());

        $this->file(['image' => UploadedFile::fake()->image('captura.png', 40, 30)]);
        $request = AppRequest::query()->sole();
        $this->assertSame('image/png', $request->image_mime);
        Storage::disk('local')->assertExists($request->image_path);

        $url = route('gestion-ia.panel.requests.image', ['app' => 'APP-61', 'ref' => $request->ref]);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');

        // The approver of the app sees it too; another member of the app does not; nobody without a session does.
        $this->flushSession();
        $this->asMember('laura@example.test', 'Laura Méndez');
        $this->get($url)->assertOk();
        $this->flushSession();
        $this->asMember('sara@example.test', 'Sara Gil');
        $this->get($url)->assertNotFound();
        $this->flushSession();
        $this->get($url)->assertForbidden();
    }

    // ---- «Mis solicitudes» ------------------------------------------------------------------------------------------

    public function test_mis_solicitudes_lists_only_the_person_s_own_requests_of_this_app(): void
    {
        $this->stored(AppRequest::STATUS_STUDY, 'andres@example.test', null, ['title' => 'La mía de cartera']);
        $this->stored(AppRequest::STATUS_STUDY, 'sara@example.test', null, ['title' => 'La de Sara']);
        $this->stored(AppRequest::STATUS_STUDY, 'andres@example.test', $this->otra, ['title' => 'La mía de otra app']);
        $this->asMember();

        $this->get(route('gestion-ia.panel.requests.index', 'APP-61'))->assertOk()
            ->assertSee('La mía de cartera')
            ->assertDontSee('La de Sara')
            ->assertDontSee('La mía de otra app');
    }

    public function test_a_request_of_another_person_or_app_is_a_404(): void
    {
        $sara = $this->stored(AppRequest::STATUS_QUESTIONS, 'sara@example.test');
        $mineElsewhere = $this->stored(AppRequest::STATUS_QUESTIONS, 'andres@example.test', $this->otra);
        $this->asMember();

        $this->get(route('gestion-ia.panel.requests.show', ['app' => 'APP-61', 'ref' => $sara->ref]))->assertNotFound();
        $this->get(route('gestion-ia.panel.requests.show', ['app' => 'APP-61', 'ref' => $mineElsewhere->ref]))->assertNotFound();
        $this->post(route('gestion-ia.panel.requests.answer', ['app' => 'APP-61', 'ref' => $sara->ref]), ['body' => 'Sí'])->assertNotFound();
        $this->get('/gestion-ia/panel/APP-61/solicitudes/S-123')->assertNotFound();
        $this->assertSame(0, AppRequestMessage::query()->count());
    }

    public function test_the_detail_shows_the_thread_state_and_rejection_reason_escaped(): void
    {
        $mine = $this->stored(AppRequest::STATUS_QUESTIONS, 'andres@example.test', null, ['title' => '<script>alert(1)</script> Filtro', 'risk' => 'bajo', 'risk_class' => 'pantallas']);
        AppRequestMessage::query()->forceCreate(['app_request_id' => $mine->id, 'side' => 'coordinator', 'body' => '¿Incluye <b>inactivos</b>?']);
        $rejected = $this->stored(AppRequest::STATUS_REJECTED, 'andres@example.test', null, ['rejected_by_side' => 'aprobador', 'rejection_reason' => 'Lo lleva otra área.']);
        $this->asMember();

        $this->get(route('gestion-ia.panel.requests.show', ['app' => 'APP-61', 'ref' => $mine->ref]))->assertOk()
            ->assertSee('Con preguntas')
            ->assertSee('Riesgo bajo · pantallas')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Filtro', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('¿Incluye &lt;b&gt;inactivos&lt;/b&gt;?', false)
            ->assertSee('Tu respuesta');

        $this->get(route('gestion-ia.panel.requests.show', ['app' => 'APP-61', 'ref' => $rejected->ref]))->assertOk()
            ->assertSee('Rechazada')
            ->assertSee('Lo lleva otra área.')
            ->assertDontSee('Tu respuesta');
    }

    public function test_an_answer_moves_the_request_back_to_study(): void
    {
        $mine = $this->stored(AppRequest::STATUS_QUESTIONS, 'andres@example.test');
        $this->asMember();

        $this->post(route('gestion-ia.panel.requests.answer', ['app' => 'APP-61', 'ref' => $mine->ref]), ['body' => 'Solo los activos.'])
            ->assertRedirect(route('gestion-ia.panel.requests.show', ['app' => 'APP-61', 'ref' => $mine->ref]))
            ->assertSessionHas('panel_status', 'Respuesta enviada. La solicitud volvió a «En estudio».');

        $this->assertSame(AppRequest::STATUS_STUDY, $mine->fresh()->status);
        $message = AppRequestMessage::query()->sole();
        $this->assertSame('requester', $message->side);
        $this->assertSame('Solo los activos.', $message->body);
    }

    public function test_an_answer_needs_a_text_and_a_request_with_questions(): void
    {
        $mine = $this->stored(AppRequest::STATUS_STUDY, 'andres@example.test');
        $this->asMember();

        $this->post(route('gestion-ia.panel.requests.answer', ['app' => 'APP-61', 'ref' => $mine->ref]), ['body' => ''])->assertSessionHasErrors('body');
        $this->post(route('gestion-ia.panel.requests.answer', ['app' => 'APP-61', 'ref' => $mine->ref]), ['body' => 'Hola'])
            ->assertSessionHas('panel_status', 'Esa solicitud ya cambió de estado. Revisa cómo va.');

        $this->assertSame(AppRequest::STATUS_STUDY, $mine->fresh()->status);
        $this->assertSame(0, AppRequestMessage::query()->count());
    }

    // ---- «Por aprobar» (the area approver) ---------------------------------------------------------------------------

    public function test_only_the_app_s_approver_opens_por_aprobar(): void
    {
        $this->stored(AppRequest::STATUS_TO_APPROVE, 'sara@example.test', null, ['title' => 'Espera aprobación']);
        $this->stored(AppRequest::STATUS_TO_APPROVE, 'sara@example.test', $this->otra, ['title' => 'De otra app']);

        $this->asMember();
        $this->get(route('gestion-ia.panel.approvals.index', 'APP-61'))->assertForbidden();

        $this->flushSession();
        $this->asMember('laura@example.test', 'Laura Méndez');
        $this->get(route('gestion-ia.panel.approvals.index', 'APP-61'))->assertOk()
            ->assertSee('Espera aprobación')
            ->assertDontSee('De otra app');
        $this->get(route('gestion-ia.panel.requests.index', 'APP-61'))->assertSee('Por aprobar');
    }

    public function test_the_approver_approves_a_waiting_request(): void
    {
        $waiting = $this->stored(AppRequest::STATUS_TO_APPROVE);
        $this->asMember('laura@example.test', 'Laura Méndez');

        $this->post(route('gestion-ia.panel.approvals.approve', ['app' => 'APP-61', 'ref' => $waiting->ref]))
            ->assertRedirect(route('gestion-ia.panel.approvals.index', 'APP-61'));

        $fresh = $waiting->fresh();
        $this->assertSame(AppRequest::STATUS_STUDY, $fresh->status);
        $this->assertSame('Laura Méndez', $fresh->approved_by_name);
        $entry = AuditEntry::query()->where('event', 'moved')->sole();
        $this->assertSame('Laura Méndez (Gestión IA)', $entry->actor_label);
        $this->assertSame('aprobador', $entry->new_values['side']);
    }

    public function test_the_approver_rejects_with_a_reason(): void
    {
        $waiting = $this->stored(AppRequest::STATUS_TO_APPROVE);
        $this->asMember('laura@example.test', 'Laura Méndez');
        $url = route('gestion-ia.panel.approvals.reject', ['app' => 'APP-61', 'ref' => $waiting->ref]);

        $this->post($url, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(AppRequest::STATUS_TO_APPROVE, $waiting->fresh()->status);

        $this->post($url, ['reason' => 'La cartera en dólares la lleva otra área.']);
        $fresh = $waiting->fresh();
        $this->assertSame(AppRequest::STATUS_REJECTED, $fresh->status);
        $this->assertSame('aprobador', $fresh->rejected_by_side);
        $this->assertSame('La cartera en dólares la lleva otra área.', $fresh->rejection_reason);
    }

    public function test_a_member_who_is_not_the_approver_cannot_approve_or_reject(): void
    {
        $waiting = $this->stored(AppRequest::STATUS_TO_APPROVE);
        $this->asMember();

        $this->post(route('gestion-ia.panel.approvals.approve', ['app' => 'APP-61', 'ref' => $waiting->ref]))->assertForbidden();
        $this->post(route('gestion-ia.panel.approvals.reject', ['app' => 'APP-61', 'ref' => $waiting->ref]), ['reason' => 'No'])->assertForbidden();
        $this->assertSame(AppRequest::STATUS_TO_APPROVE, $waiting->fresh()->status);
    }

    public function test_the_approver_cannot_act_on_another_app_or_another_state(): void
    {
        $elsewhere = $this->stored(AppRequest::STATUS_TO_APPROVE, 'sara@example.test', $this->otra);
        $highRisk = $this->stored(AppRequest::STATUS_TO_AUTHORIZE, 'sara@example.test', null, ['risk' => 'alto', 'risk_class' => 'permisos']);
        $this->asMember('laura@example.test', 'Laura Méndez');

        $this->post(route('gestion-ia.panel.approvals.approve', ['app' => 'APP-61', 'ref' => $elsewhere->ref]))->assertNotFound();
        $this->post(route('gestion-ia.panel.approvals.approve', ['app' => 'APP-61', 'ref' => $highRisk->ref]))
            ->assertSessionHas('panel_status', 'Esa solicitud ya cambió de estado. Revisa cómo va.');

        $this->assertSame(AppRequest::STATUS_TO_APPROVE, $elsewhere->fresh()->status);
        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $highRisk->fresh()->status);
    }

    public function test_a_signed_in_tracker_user_files_under_their_microsoft_account(): void
    {
        $user = User::factory()->reader()->create();
        $identity = $this->signIn($user, $this->segurex);
        $identity->forceFill(['email' => 'andres@example.test'])->save();

        $this->file();

        $request = AppRequest::query()->sole();
        $this->assertSame($user->id, (int) $request->requester_user_id);
        $this->assertSame((string) $identity->object_id, $request->requester_object_id);
        $this->get(route('gestion-ia.panel.requests.index', 'APP-61'))->assertSee($request->title);
    }

    public function test_the_panel_has_the_tab_bar_and_a_proponer_mejora_link_per_check(): void
    {
        $this->asMember();

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()
            ->assertSee('Mis solicitudes')
            ->assertSee('Nueva solicitud para esta app')
            ->assertSee(route('gestion-ia.panel.requests.create', ['app' => 'APP-61', 'prueba' => $this->analystCheck->id]), false);
    }
}
