<?php

namespace Tests\Feature\GestionIa;

use App\Models\AppRequest;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Correction;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\GestionIaToken;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Support\GestionIa\PanelViewer;
use App\Support\GestionIa\ReceiveDeployment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\TestCase;

/**
 * G3: a deployment record cites the requests it delivers (`requests: [ref]`, additive to contract 1.0). Each cited request
 * in `en_desarrollo` becomes `desplegada` with a check for its requester only; «Funciona» makes it `verificada`, «No
 * funciona» sends it back to `en_desarrollo` and still makes the correction. 1.0 records and their idempotency are
 * unchanged. Invented data only.
 */
class GestionIaRequestLinkTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;

    private const BASE = 'https://tracker.example.test/api/v1/gestion-ia';

    private TrackedApp $cartera;

    private TrackedApp $otra;

    private ProjectRole $analista;

    private Company $segurex;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Storage::fake('local');
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['gestion_ia.require_https' => true]);

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $this->otra = TrackedApp::factory()->create(['code' => 'APP-62', 'name' => 'Portal de proveedores']);
        $this->analista = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'analista-cartera', 'name' => 'Analista de cartera']);
        ProjectRoleMember::factory()->for($this->analista, 'role')->create(['name' => 'Andrés Pineda', 'email' => 'andres@example.test']);
        ProjectRoleMember::factory()->for($this->analista, 'role')->create(['name' => 'Sara Gil', 'email' => 'sara@example.test']);
        [$this->token] = GestionIaToken::issueForApp($this->cartera, 'Coordinador');
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function objectId(string $email): string
    {
        return 'aaaaaaaa-0000-4000-8000-'.substr(md5($email), 0, 12);
    }

    /** @param array<string, mixed> $extra */
    private function send(array $extra = []): TestResponse
    {
        $record = array_merge([
            'id' => '20261130-1000-cartera-c3d4e5f',
            'office' => 'cartera',
            'date' => '2026-11-30T10:00:00-05:00',
            'version' => 'c3d4e5f',
            'result' => 'ok',
            'summary' => 'Filtro por varios asesores',
            'checks' => [['role' => 'analista-cartera', 'text' => 'Filtra por dos asesores.']],
        ], $extra);

        return $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
            ->json('POST', self::BASE.'/deployments', $record, ['HTTPS' => 'on']);
    }

    private function request(string $status = AppRequest::STATUS_DEVELOPMENT, ?TrackedApp $app = null, string $email = 'andres@example.test'): AppRequest
    {
        return AppRequest::factory()->for($app ?? $this->cartera, 'app')->create([
            'status' => $status,
            'title' => 'Filtrar el informe por varios asesores',
            'requester_name' => 'Andrés Pineda',
            'requester_tenant_id' => $this->segurex->tenant_id,
            'requester_object_id' => $this->objectId($email),
            'requester_role_id' => $this->analista->id,
            'requester_role_key' => 'analista-cartera',
            'risk' => 'bajo',
            'risk_class' => 'pantallas',
        ]);
    }

    private function asMember(string $email = 'andres@example.test', string $name = 'Andrés Pineda'): void
    {
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => $email, 'name' => $name, 'tenant_id' => $this->segurex->tenant_id,
            'object_id' => $this->objectId($email), 'started_at' => now()->getTimestamp(),
        ]]);
    }

    // ---- Contract 1.0 is unchanged ------------------------------------------------------------------------------------

    public function test_a_record_without_requests_keeps_the_1_0_fingerprint_and_idempotency(): void
    {
        $this->send()->assertCreated()->assertJsonPath('data.requests', []);
        $this->send()->assertOk()->assertJsonPath('created', false);

        $deployment = Deployment::query()->sole();
        // The 1.0 normalised record: the same keys in the same order, no `requests` key.
        $v10 = [
            'id' => '20261130-1000-cartera-c3d4e5f', 'office' => 'cartera', 'date' => '2026-11-30T10:00:00-05:00',
            'version' => 'c3d4e5f', 'previous' => null, 'prs' => [], 'url' => null, 'result' => 'ok',
            'summary' => 'Filtro por varios asesores', 'qa_before' => null, 'qa_after' => null, 'audiences' => [],
            'changes' => null, 'checks' => [['role' => 'analista-cartera', 'text' => 'Filtra por dos asesores.']],
            'technical_report' => null,
        ];
        $this->assertSame(ReceiveDeployment::fingerprint($v10), $deployment->payload_hash);

        $this->send(['requests' => []])->assertOk()->assertJsonPath('created', false);
    }

    // ---- Linking ------------------------------------------------------------------------------------------------------

    public function test_a_cited_request_in_development_is_deployed_with_a_check_for_its_requester(): void
    {
        $request = $this->request();

        $this->send(['requests' => [$request->ref]])->assertCreated()
            ->assertJsonPath('data.requests.0.ref', $request->ref)
            ->assertJsonPath('data.requests.0.status', 'desplegada')
            ->assertJsonPath('data.checks_total', 2);

        $deployment = Deployment::query()->sole();
        $fresh = $request->fresh();
        $this->assertSame(AppRequest::STATUS_DEPLOYED, $fresh->status);
        $this->assertSame($deployment->id, (int) $fresh->deployment_id);

        $check = DeploymentCheck::query()->where('app_request_id', $request->id)->sole();
        $this->assertSame(2, (int) $check->position);
        $this->assertSame($this->analista->id, (int) $check->project_role_id);
        $this->assertSame('analista-cartera', $check->role_key);
        $this->assertStringContainsString('Filtrar el informe por varios asesores', $check->text);

        $entry = AuditEntry::query()->where('auditable_type', $request->getMorphClass())->where('event', 'moved')->sole();
        $this->assertSame('Gestión IA (cartera)', $entry->actor_label);
        $this->assertSame('desplegada', $entry->new_values['status']);
    }

    public function test_requests_in_other_states_are_left_as_they_are(): void
    {
        $study = $this->request(AppRequest::STATUS_STUDY);
        $locked = $this->request(AppRequest::STATUS_TO_AUTHORIZE);

        $this->send(['requests' => [$study->ref, $locked->ref]])->assertCreated()->assertJsonPath('data.requests', []);

        $this->assertSame(AppRequest::STATUS_STUDY, $study->fresh()->status);
        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $locked->fresh()->status);
        $this->assertSame(0, DeploymentCheck::query()->whereNotNull('app_request_id')->count());
    }

    public function test_an_unknown_ref_or_one_of_another_app_is_refused_and_nothing_is_made(): void
    {
        $elsewhere = $this->request(AppRequest::STATUS_DEVELOPMENT, $this->otra);

        $this->send(['requests' => ['S-ZZZZZZZZZZ']])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->send(['requests' => [$elsewhere->ref]])->assertStatus(422)->assertJsonPath('error.fields.requests.0', 'Unknown request ref: '.$elsewhere->ref);
        $this->send(['requests' => ['nada']])->assertStatus(422);
        $this->send(['requests' => 'S-ZZZZZZZZZZ'])->assertStatus(422);

        $this->assertSame(0, Deployment::query()->count());
        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $elsewhere->fresh()->status);
    }

    public function test_a_rollback_deploys_no_request(): void
    {
        $request = $this->request();

        $this->send(['result' => 'rolled_back', 'requests' => [$request->ref]])->assertCreated();

        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $request->fresh()->status);
        $this->assertTrue(Deployment::query()->sole()->isClosed());
    }

    public function test_a_delivery_with_only_a_request_check_stays_open(): void
    {
        $request = $this->request();

        $this->send(['checks' => [], 'requests' => [$request->ref]])->assertCreated()->assertJsonPath('data.status', 'open');
    }

    public function test_the_same_record_with_requests_replays_and_a_different_one_conflicts(): void
    {
        $request = $this->request();
        $other = $this->request();

        $this->send(['requests' => [$request->ref]])->assertCreated();
        $this->send(['requests' => [$request->ref]])->assertOk()->assertJsonPath('created', false);
        $this->send(['requests' => [$request->ref, $other->ref]])->assertStatus(409);
        $this->send()->assertStatus(409);

        $this->assertSame(1, DeploymentCheck::query()->whereNotNull('app_request_id')->count());
        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $other->fresh()->status);
    }

    // ---- The requester verifies -----------------------------------------------------------------------------------------

    public function test_only_the_requester_sees_the_check_of_their_request(): void
    {
        $request = $this->request();
        $this->send(['requests' => [$request->ref]])->assertCreated();

        $this->asMember();
        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()->assertSee('Filtrar el informe por varios asesores');

        $this->flushSession();
        $this->asMember('sara@example.test', 'Sara Gil');
        $this->get(route('gestion-ia.panel.show', 'APP-61'))->assertOk()
            ->assertSee('Filtra por dos asesores.')
            ->assertDontSee('Filtrar el informe por varios asesores');

        $check = DeploymentCheck::query()->where('app_request_id', $request->id)->sole();
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $check->id]))->assertNotFound();
        $this->assertTrue($check->fresh()->isPending());
    }

    public function test_funciona_verifies_the_request(): void
    {
        $request = $this->request();
        $this->send(['requests' => [$request->ref]])->assertCreated();
        $check = DeploymentCheck::query()->where('app_request_id', $request->id)->sole();

        $this->asMember();
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $check->id]))->assertRedirect();

        $this->assertSame(AppRequest::STATUS_VERIFIED, $request->fresh()->status);
        $entry = AuditEntry::query()->where('auditable_type', $request->getMorphClass())->where('event', 'moved')->latest('id')->first();
        $this->assertSame('Andrés Pineda (Gestión IA)', $entry->actor_label);
    }

    public function test_no_funciona_sends_the_request_back_to_development_and_makes_the_correction(): void
    {
        $request = $this->request();
        $this->send(['requests' => [$request->ref]])->assertCreated();
        $check = DeploymentCheck::query()->where('app_request_id', $request->id)->sole();

        $this->asMember();
        $this->post(route('gestion-ia.panel.checks.fail', ['app' => 'APP-61', 'checkId' => $check->id]), [
            'reason' => 'Solo filtra por el primero.',
            'image' => UploadedFile::fake()->image('captura.png', 40, 30),
        ])->assertRedirect();

        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $request->fresh()->status);
        $this->assertSame(1, Correction::query()->count());
        $this->assertSame(DeploymentCheck::STATUS_FAILED, $check->fresh()->status);
    }
}
