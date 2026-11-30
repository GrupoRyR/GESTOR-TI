<?php

namespace Tests\Feature\GestionIa;

use App\Models\AppRequest;
use App\Models\AppRequestMessage;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\GestionIaToken;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G3 B3 «Solicitudes» in the Tracker: Admin and Gerencia see every request (filters by state and app, the detail with
 * thread, risk, history and screenshot); only a signed-in Admin authorizes or rejects a high-risk request, with one tap.
 * A member-only session, the area approver, Gerencia and the bridge token never authorize. Invented data only.
 */
class GestionIaRequestsScreenTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private TrackedApp $cartera;

    private TrackedApp $otra;

    private Company $segurex;

    private AppRequest $highRisk;

    private AppRequest $questions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Storage::fake('local');

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $this->otra = TrackedApp::factory()->create(['code' => 'APP-62', 'name' => 'Portal de proveedores']);
        $gerente = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera', 'is_approver' => true]);
        ProjectRoleMember::factory()->for($gerente, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);

        $this->highRisk = AppRequest::factory()->for($this->cartera, 'app')->create([
            'status' => AppRequest::STATUS_TO_AUTHORIZE, 'risk' => 'alto', 'risk_class' => 'permisos',
            'title' => 'Entrar con el usuario de SAP además de Microsoft',
        ]);
        $this->questions = AppRequest::factory()->for($this->cartera, 'app')->create([
            'status' => AppRequest::STATUS_QUESTIONS, 'risk' => 'bajo', 'risk_class' => 'pantallas',
            'title' => 'Filtrar el informe por <b>varios</b> asesores',
            'requester_name' => 'Andrés Pineda',
        ]);
        AppRequestMessage::query()->forceCreate(['app_request_id' => $this->questions->id, 'side' => 'coordinator', 'body' => '¿Incluye los asesores inactivos?']);
        AppRequest::factory()->for($this->otra, 'app')->create(['status' => AppRequest::STATUS_STUDY, 'title' => 'Pedidos por proveedor']);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function as(string $role): User
    {
        $user = User::factory()->{$role}()->create();
        $identity = $this->signIn($user, $this->segurex);
        $identity->forceFill(['email' => $role.'@example.test'])->save();

        return $user;
    }

    private function authorizeUrl(?AppRequest $request = null): string
    {
        return route('gestion-ia.requests.authorize', ($request ?? $this->highRisk)->id);
    }

    // ---- Who sees B3 ------------------------------------------------------------------------------------------------

    public function test_a_guest_is_sent_to_sign_in_and_other_roles_get_403(): void
    {
        $this->get(route('gestion-ia.requests.index'))->assertRedirect('/login');

        $this->as('reader');
        $this->get(route('gestion-ia.requests.index'))->assertForbidden();
        $this->get(route('gestion-ia.requests.show', $this->highRisk->id))->assertForbidden();
    }

    public function test_gerencia_sees_every_request_without_the_authorize_buttons(): void
    {
        $this->as('gerencia');

        $this->get(route('gestion-ia.requests.index'))->assertOk()
            ->assertSee('Entrar con el usuario de SAP además de Microsoft')
            ->assertSee('Pedidos por proveedor')
            ->assertSee('Riesgo alto · permisos')
            ->assertSee('Riesgo alto: espera la autorización del dueño.')
            ->assertDontSee('>Autorizar<', false);
    }

    public function test_an_admin_sees_the_one_tap_authorization_with_the_microsoft_account(): void
    {
        $this->as('admin');

        $this->get(route('gestion-ia.requests.index'))->assertOk()
            ->assertSee('Entraste con Microsoft como admin@example.test')
            ->assertSee($this->authorizeUrl(), false);
    }

    public function test_the_list_filters_by_state_and_app(): void
    {
        $this->as('gerencia');

        $this->get(route('gestion-ia.requests.index', ['estado' => 'por_autorizar']))->assertOk()
            ->assertSee('Entrar con el usuario de SAP')
            ->assertDontSee('Filtrar el informe')
            ->assertDontSee('Pedidos por proveedor');
        $this->get(route('gestion-ia.requests.index', ['app' => 'APP-62']))->assertOk()
            ->assertSee('Pedidos por proveedor')
            ->assertDontSee('Entrar con el usuario de SAP');
        $this->get(route('gestion-ia.requests.index', ['estado' => 'otra-cosa', 'app' => '<x>']))->assertOk()
            ->assertSee('Pedidos por proveedor');
    }

    public function test_the_detail_shows_the_thread_risk_history_and_screenshot_escaped(): void
    {
        Storage::disk('local')->put('corrections/'.$this->cartera->id.'/captura.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $this->questions->forceFill(['image_path' => 'corrections/'.$this->cartera->id.'/captura.png', 'image_mime' => 'image/png'])->save();
        AuditEntry::query()->forceCreate([
            'auditable_type' => $this->questions->getMorphClass(), 'auditable_id' => $this->questions->id, 'app_id' => $this->cartera->id,
            'event' => 'moved', 'channel' => 'api', 'actor_label' => 'Gestión IA (puente)',
            'old_values' => ['status' => 'en_estudio'], 'new_values' => ['status' => 'con_preguntas'],
        ]);
        $this->as('gerencia');

        $this->get(route('gestion-ia.requests.show', $this->questions->id))->assertOk()
            ->assertSee('Filtrar el informe por &lt;b&gt;varios&lt;/b&gt; asesores', false)
            ->assertSee('Andrés Pineda')
            ->assertSee('¿Incluye los asesores inactivos?')
            ->assertSee('Riesgo bajo · pantallas')
            ->assertSee('Gestión IA (puente)')
            ->assertSee('Pasó a «Con preguntas»')
            ->assertSee(route('gestion-ia.requests.image', $this->questions->id), false);

        $this->get(route('gestion-ia.requests.image', $this->questions->id))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    // ---- The owner's one-tap authorization ---------------------------------------------------------------------------

    public function test_a_signed_in_admin_authorizes_a_high_risk_request(): void
    {
        $admin = $this->as('admin');

        $this->put($this->authorizeUrl())->assertRedirect(route('gestion-ia.requests.show', $this->highRisk->id));

        $fresh = $this->highRisk->fresh();
        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $fresh->status);
        $this->assertSame($admin->id, (int) $fresh->authorized_by);
        $this->assertNotNull($fresh->authorized_at);
        $entry = AuditEntry::query()->where('event', 'moved')->sole();
        $this->assertSame($admin->id, (int) $entry->user_id);
        $this->assertSame('dueno', $entry->new_values['side']);
    }

    public function test_an_admin_rejects_with_a_reason(): void
    {
        $this->as('admin');
        $url = route('gestion-ia.requests.reject', $this->highRisk->id);

        $this->put($url, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $this->highRisk->fresh()->status);

        $this->put($url, ['reason' => 'Las credenciales de SAP no salen de SAP.']);
        $fresh = $this->highRisk->fresh();
        $this->assertSame(AppRequest::STATUS_REJECTED, $fresh->status);
        $this->assertSame('dueno', $fresh->rejected_by_side);
        $this->assertSame('Las credenciales de SAP no salen de SAP.', $fresh->rejection_reason);
    }

    public function test_only_a_request_waiting_for_authorization_can_be_authorized(): void
    {
        $this->as('admin');

        $this->put($this->authorizeUrl($this->questions))->assertSessionHas('status', 'Esa solicitud ya cambió de estado. Revisa cómo va.');
        $this->assertSame(AppRequest::STATUS_QUESTIONS, $this->questions->fresh()->status);
    }

    public function test_gerencia_cannot_authorize_or_reject(): void
    {
        $this->as('gerencia');

        $this->put($this->authorizeUrl())->assertForbidden();
        $this->put(route('gestion-ia.requests.reject', $this->highRisk->id), ['reason' => 'No'])->assertForbidden();
        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $this->highRisk->fresh()->status);
    }

    public function test_a_member_session_and_the_area_approver_cannot_authorize(): void
    {
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test', 'name' => 'Laura Méndez', 'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'started_at' => now()->getTimestamp(),
        ]]);

        $this->put($this->authorizeUrl())->assertRedirect('/login');
        $this->post(route('gestion-ia.panel.approvals.approve', ['app' => 'APP-61', 'ref' => $this->highRisk->ref]))
            ->assertSessionHas('panel_status', 'Esa solicitud ya cambió de estado. Revisa cómo va.');
        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $this->highRisk->fresh()->status);
    }

    public function test_a_tracker_user_who_is_the_approver_cannot_authorize(): void
    {
        $user = User::factory()->reader()->create();
        $identity = $this->signIn($user, $this->segurex);
        $identity->forceFill(['email' => 'laura@example.test'])->save();

        $this->put($this->authorizeUrl())->assertForbidden();
        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $this->highRisk->fresh()->status);
    }

    public function test_a_link_or_a_token_alone_never_authorizes(): void
    {
        [$bridge] = GestionIaToken::issueBridge('Puente del centro');

        $this->get($this->authorizeUrl())->assertStatus(405);
        $this->withHeaders(['Authorization' => 'Bearer '.$bridge, 'Accept' => 'application/json'])
            ->put($this->authorizeUrl())->assertUnauthorized();
        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $this->highRisk->fresh()->status);
    }

    public function test_the_section_has_the_solicitudes_tab(): void
    {
        $this->as('gerencia');

        $this->get(route('gestion-ia.deployments.index'))->assertOk()->assertSee(route('gestion-ia.requests.index'), false);
    }
}
