<?php

namespace Tests\Feature\GestionIa;

use App\Models\AppRequest;
use App\Models\AppRequestMessage;
use App\Models\Company;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\GestionIaToken;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G3 security review, round 1: an authorization does not survive a new question (M1), the bridge sees only requests the
 * area approver approved (L1), the approver opens only the screenshots of requests waiting for them (L2), and the check of a
 * request is its requester's alone, also for an admin (L3). Invented data only.
 */
class GestionIaReviewFixesTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private const BASE = 'https://tracker.example.test/api/v1/gestion-ia/bridge';

    private TrackedApp $cartera;

    private Company $segurex;

    private string $bridge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Storage::fake('local');
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['gestion_ia.require_https' => true]);

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $gerente = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera', 'is_approver' => true]);
        ProjectRoleMember::factory()->for($gerente, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);
        [$this->bridge] = GestionIaToken::issueBridge('Puente');
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function api(string $method, string $path, array $data = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->bridge])
            ->json($method, self::BASE.$path, $data, ['HTTPS' => 'on']);
    }

    private function request(array $values): AppRequest
    {
        return AppRequest::factory()->for($this->cartera, 'app')->create($values + ['approved_at' => now(), 'approved_by_name' => 'Laura Méndez']);
    }

    public function test_a_question_on_an_authorized_high_risk_request_needs_the_owner_again(): void
    {
        $request = $this->request(['status' => AppRequest::STATUS_DEVELOPMENT, 'risk' => 'alto', 'risk_class' => 'permisos', 'authorized_at' => now()]);

        $this->api('POST', '/requests/'.$request->ref.'/questions', ['body' => '¿También para otro rol?'])->assertOk()->assertJsonPath('data.authorized', false);
        $request->forceFill(['status' => AppRequest::STATUS_STUDY])->save();
        AppRequestMessage::query()->forceCreate(['app_request_id' => $request->id, 'side' => 'requester', 'body' => 'Sí, y con permisos de administrador.']);

        $this->api('POST', '/requests/'.$request->ref.'/state', ['status' => 'en_desarrollo'])->assertStatus(409);
        $this->api('POST', '/requests/'.$request->ref.'/risk', ['risk' => 'alto', 'class' => 'permisos'])->assertOk()->assertJsonPath('data.status', 'por_autorizar');
    }

    public function test_the_bridge_sees_only_requests_the_approver_approved(): void
    {
        $waiting = $this->request(['status' => AppRequest::STATUS_TO_APPROVE, 'approved_at' => null, 'title' => 'Sin aprobar']);
        $turnedDown = $this->request(['status' => AppRequest::STATUS_REJECTED, 'approved_at' => null, 'rejected_by_side' => 'aprobador', 'rejection_reason' => 'No', 'title' => 'Rechazada por el aprobador']);
        $this->request(['status' => AppRequest::STATUS_REJECTED, 'rejected_by_side' => 'coordinador', 'rejection_reason' => 'Ya existe', 'title' => 'Rechazada por el coordinador']);

        $this->api('GET', '/requests?status=por_aprobar')->assertStatus(422);
        $this->assertSame(['Rechazada por el coordinador'], array_column($this->api('GET', '/requests?status=rechazada')->json('data'), 'title'));
        $this->api('GET', '/requests/'.$waiting->ref)->assertNotFound();
        $this->api('GET', '/requests/'.$turnedDown->ref)->assertNotFound();
        $this->api('POST', '/requests/'.$waiting->ref.'/questions', ['body' => 'Hola'])->assertNotFound();
    }

    public function test_the_approver_opens_only_screenshots_of_requests_waiting_for_them(): void
    {
        Storage::disk('local')->put('corrections/'.$this->cartera->id.'/a.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $image = ['image_path' => 'corrections/'.$this->cartera->id.'/a.png', 'image_mime' => 'image/png'];
        $waiting = $this->request(['status' => AppRequest::STATUS_TO_APPROVE, 'approved_at' => null] + $image);
        $later = $this->request(['status' => AppRequest::STATUS_DEVELOPMENT] + $image);
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test', 'name' => 'Laura Méndez', 'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-000000000077', 'started_at' => now()->getTimestamp(),
        ]]);

        $this->get(route('gestion-ia.panel.requests.image', ['app' => 'APP-61', 'ref' => $waiting->ref]))->assertOk();
        $this->get(route('gestion-ia.panel.requests.image', ['app' => 'APP-61', 'ref' => $later->ref]))->assertNotFound();
    }

    public function test_an_admin_does_not_see_or_verify_the_check_of_someone_else_s_request(): void
    {
        $request = $this->request(['status' => AppRequest::STATUS_DEPLOYED]);
        $delivery = Deployment::factory()->for($this->cartera, 'app')->create();
        $check = DeploymentCheck::factory()->create(['deployment_id' => $delivery->id, 'app_request_id' => $request->id, 'role_key' => 'analista-cartera', 'position' => 1, 'text' => 'Prueba tu solicitud ajena.']);
        DeploymentCheck::factory()->create(['deployment_id' => $delivery->id, 'role_key' => 'otro', 'position' => 2, 'text' => 'Prueba normal del rol.']);
        $admin = User::factory()->admin()->create();
        $this->signIn($admin, $this->segurex);

        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Prueba normal del rol.')->assertDontSee('Prueba tu solicitud ajena.');
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $check->id]))->assertNotFound();
        $this->assertSame(AppRequest::STATUS_DEPLOYED, $request->fresh()->status);
    }
}
