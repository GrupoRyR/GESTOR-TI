<?php

namespace Tests\Feature\GestionIa;

use App\Models\AppRequest;
use App\Models\AppRequestMessage;
use App\Models\Company;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\GestionIaBridgeEvent;
use App\Models\GestionIaTask;
use App\Models\GestionIaToken;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\Setting;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\BridgeEvents;
use App\Support\GestionIa\PanelViewer;
use App\Support\GestionIa\RequestDesk;
use App\Support\GestionIa\RequestFlow;
use App\Support\GestionIa\TaskBoard;
use App\Support\GestionIa\VerifyCheck;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * Contract 1.5 (T2): the append-only change events that `GET /bridge/changes` counts. Each kind of change writes its
 * event in its own transaction (a rolled-back change leaves none), a move made by the bridge writes nothing, and the daily
 * pruning keeps 30 days and the newest event. Invented data only.
 */
class GestionIaBridgeEventsTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private Company $segurex;

    private TrackedApp $cartera;

    private ProjectRole $gerente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Storage::fake('local');
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['gestion_ia.require_https' => true]);

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $this->gerente = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera']);
        ProjectRoleMember::factory()->for($this->gerente, 'role')->create(['name' => 'Laura Méndez', 'email' => 'laura@example.test']);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    /** @return array<string, int> */
    private function events(): array
    {
        return GestionIaBridgeEvent::query()->orderBy('id')->pluck('type')->countBy()->all();
    }

    private function rolledBack(callable $change): void
    {
        try {
            DB::transaction(function () use ($change): void {
                $change();

                throw new RuntimeException('Something later in the same transaction failed.');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('Something later in the same transaction failed.', $e->getMessage());

            return;
        }

        $this->fail('The transaction should have been rolled back.');
    }

    private function check(string $status = DeploymentCheck::STATUS_PENDING): DeploymentCheck
    {
        $delivery = Deployment::factory()->for($this->cartera, 'app')->create(['version' => 'b1c2b2e']);

        return DeploymentCheck::factory()->create([
            'deployment_id' => $delivery->id,
            'project_role_id' => $this->gerente->id,
            'role_key' => 'gerente-cartera',
            'position' => 1,
            'text' => 'Abre el informe del mes y revisa el total.',
            'status' => $status,
            'verified_at' => $status === DeploymentCheck::STATUS_PENDING ? null : now(),
        ]);
    }

    // ---- marks ---------------------------------------------------------------------------------------------------------

    public function test_the_owner_hecho_writes_one_marks_event(): void
    {
        $owner = User::factory()->admin()->create();
        Setting::query()->updateOrCreate(['key' => Settings::GESTION_IA_OWNER], ['value' => (string) $owner->id]);
        $this->signIn($owner, $this->segurex);
        $task = GestionIaTask::factory()->create();

        $this->put(route('gestion-ia.tasks.done', $task->id))->assertRedirect();
        $this->put(route('gestion-ia.tasks.done', $task->id))->assertRedirect();

        $this->assertSame(GestionIaTask::STATUS_DONE, $task->fresh()->status);
        $this->assertSame([BridgeEvents::MARKS => 1], $this->events(), 'A second tap on a done task changes nothing.');
    }

    public function test_a_rolled_back_hecho_leaves_no_marks_event(): void
    {
        $task = GestionIaTask::factory()->create();

        $this->rolledBack(fn () => $this->assertTrue(TaskBoard::markDone($task)));

        $this->assertSame(GestionIaTask::STATUS_PENDING, $task->fresh()->status);
        $this->assertSame([], $this->events());
    }

    // ---- requests ------------------------------------------------------------------------------------------------------

    public function test_a_move_by_a_person_writes_a_requests_event(): void
    {
        $request = AppRequest::factory()->for($this->cartera, 'app')->status(AppRequest::STATUS_TO_APPROVE)->create();

        DB::transaction(fn () => RequestFlow::move($request, AppRequest::STATUS_STUDY, RequestFlow::APPROVER));

        $this->assertSame([BridgeEvents::REQUESTS => 1], $this->events());
    }

    public function test_a_rolled_back_move_leaves_no_requests_event(): void
    {
        $request = AppRequest::factory()->for($this->cartera, 'app')->status(AppRequest::STATUS_TO_APPROVE)->create();

        $this->rolledBack(fn () => RequestFlow::move($request, AppRequest::STATUS_STUDY, RequestFlow::APPROVER));

        $this->assertSame(AppRequest::STATUS_TO_APPROVE, $request->fresh()->status);
        $this->assertSame([], $this->events());
    }

    public function test_a_move_made_by_the_bridge_writes_nothing(): void
    {
        [$token] = GestionIaToken::issueBridge('Puente del centro');
        $request = AppRequest::factory()->for($this->cartera, 'app')->status(AppRequest::STATUS_STUDY)->create(['approved_at' => now()]);

        $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$token])
            ->json('POST', 'https://tracker.example.test/api/v1/gestion-ia/bridge/requests/'.$request->ref.'/questions', ['body' => '¿Solo los clientes activos?'], ['HTTPS' => 'on'])
            ->assertOk();

        $this->assertSame(AppRequest::STATUS_QUESTIONS, $request->fresh()->status);
        $this->assertSame([], $this->events(), 'The bridge already knows about its own moves and questions.');
    }

    public function test_a_deployment_that_delivers_a_request_writes_a_requests_event(): void
    {
        $request = AppRequest::factory()->for($this->cartera, 'app')->status(AppRequest::STATUS_DEVELOPMENT)->create();

        DB::transaction(fn () => RequestFlow::move($request, AppRequest::STATUS_DEPLOYED, RequestFlow::DEPLOYMENT));

        $this->assertSame([BridgeEvents::REQUESTS => 1], $this->events());
    }

    // ---- answers -------------------------------------------------------------------------------------------------------

    public function test_the_requester_answer_writes_an_answers_and_a_requests_event(): void
    {
        $request = AppRequest::factory()->for($this->cartera, 'app')->status(AppRequest::STATUS_QUESTIONS)->create([
            'requester_tenant_id' => $this->segurex->tenant_id,
            'requester_object_id' => 'aaaaaaaa-0000-4000-8000-'.substr(md5('laura@example.test'), 0, 12),
        ]);
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test',
            'name' => 'Laura Méndez',
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-'.substr(md5('laura@example.test'), 0, 12),
            'started_at' => now()->getTimestamp(),
        ]]);

        $this->post(route('gestion-ia.panel.requests.answer', ['app' => 'APP-61', 'ref' => $request->ref]), ['body' => 'Solo los activos.'])
            ->assertRedirect();

        $this->assertSame(AppRequest::STATUS_STUDY, $request->fresh()->status);
        $this->assertSame([BridgeEvents::ANSWERS => 1, BridgeEvents::REQUESTS => 1], $this->events());
    }

    public function test_only_a_requester_message_is_an_answer(): void
    {
        $request = AppRequest::factory()->for($this->cartera, 'app')->status(AppRequest::STATUS_QUESTIONS)->create();
        $desk = app(RequestDesk::class);

        DB::transaction(fn () => $desk->message($request, AppRequestMessage::SIDE_COORDINATOR, '¿Solo los activos?'));
        $this->assertSame([], $this->events());

        DB::transaction(fn () => $desk->message($request, AppRequestMessage::SIDE_REQUESTER, 'Sí, solo los activos.', 'Persona'));
        $this->assertSame([BridgeEvents::ANSWERS => 1], $this->events());
    }

    public function test_a_rolled_back_answer_leaves_no_answers_event(): void
    {
        $request = AppRequest::factory()->for($this->cartera, 'app')->status(AppRequest::STATUS_QUESTIONS)->create();

        $this->rolledBack(fn () => app(RequestDesk::class)->message($request, AppRequestMessage::SIDE_REQUESTER, 'Sí.', 'Persona'));

        $this->assertSame(0, AppRequestMessage::query()->count());
        $this->assertSame([], $this->events());
    }

    // ---- checks --------------------------------------------------------------------------------------------------------

    public function test_a_failed_check_writes_a_checks_event(): void
    {
        $check = $this->check();
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test',
            'name' => 'Laura Méndez',
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-'.substr(md5('laura@example.test'), 0, 12),
            'started_at' => now()->getTimestamp(),
        ]]);

        $this->post(route('gestion-ia.panel.checks.fail', ['app' => 'APP-61', 'checkId' => $check->id]), [
            'reason' => 'El total dice 1.240 y SAP dice 1.236.',
            'image' => UploadedFile::fake()->image('captura.png', 40, 30),
        ])->assertRedirect();

        $this->assertSame(DeploymentCheck::STATUS_FAILED, $check->fresh()->status);
        $this->assertSame([BridgeEvents::CHECKS => 1], $this->events());
    }

    public function test_a_passed_check_writes_nothing(): void
    {
        $check = $this->check();
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test',
            'name' => 'Laura Méndez',
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-'.substr(md5('laura@example.test'), 0, 12),
            'started_at' => now()->getTimestamp(),
        ]]);

        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $check->id]))->assertRedirect();

        $this->assertSame(DeploymentCheck::STATUS_PASSED, $check->fresh()->status);
        $this->assertSame([], $this->events());
    }

    public function test_a_check_put_back_to_pending_writes_a_checks_event(): void
    {
        $check = $this->check(DeploymentCheck::STATUS_PASSED);
        $admin = User::factory()->admin()->create();

        app(VerifyCheck::class)->reset($admin, (int) $check->deployment_id, (int) $check->id);
        app(VerifyCheck::class)->reset($admin, (int) $check->deployment_id, (int) $check->id);

        $this->assertSame(DeploymentCheck::STATUS_PENDING, $check->fresh()->status);
        $this->assertSame([BridgeEvents::CHECKS => 1], $this->events(), 'A check already pending changes nothing.');
    }

    public function test_a_rolled_back_reset_leaves_no_checks_event(): void
    {
        $check = $this->check(DeploymentCheck::STATUS_PASSED);
        $admin = User::factory()->admin()->create();

        $this->rolledBack(fn () => app(VerifyCheck::class)->reset($admin, (int) $check->deployment_id, (int) $check->id));

        $this->assertSame(DeploymentCheck::STATUS_PASSED, $check->fresh()->status);
        $this->assertSame([], $this->events());
    }

    // ---- the table -----------------------------------------------------------------------------------------------------

    public function test_an_unknown_type_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        BridgeEvents::record('texts');
    }

    public function test_an_event_holds_its_type_and_time_only(): void
    {
        $this->freezeSecond();
        DB::transaction(fn () => BridgeEvents::record(BridgeEvents::CHECKS));

        $row = (array) DB::table('gestion_ia_bridge_events')->first();
        $this->assertSame(['id', 'type', 'created_at'], array_keys($row));
        $this->assertSame(BridgeEvents::CHECKS, $row['type']);
        $this->assertSame(now()->format('Y-m-d H:i:s'), (string) $row['created_at']);
    }

    // ---- pruning -------------------------------------------------------------------------------------------------------

    public function test_pruning_keeps_30_days_and_the_newest_event(): void
    {
        $old = GestionIaBridgeEvent::factory()->count(3)->create(['created_at' => now()->subDays(31)]);
        $recent = GestionIaBridgeEvent::factory()->create(['created_at' => now()->subDays(29)]);

        $this->artisan('gestion-ia:bridge-events-prune')->expectsOutput('Gestión IA bridge events: 3 older than 30 days deleted.')->assertSuccessful();

        $this->assertSame([$recent->id], GestionIaBridgeEvent::query()->pluck('id')->all());
        $this->assertCount(3, $old);
    }

    public function test_pruning_never_removes_the_newest_event_so_the_cursor_never_goes_back(): void
    {
        GestionIaBridgeEvent::factory()->count(2)->create(['created_at' => now()->subDays(40)]);
        $newest = GestionIaBridgeEvent::query()->max('id');

        $this->artisan('gestion-ia:bridge-events-prune')->assertSuccessful();

        $this->assertSame([(int) $newest], GestionIaBridgeEvent::query()->pluck('id')->map(fn ($id) => (int) $id)->all());
    }
}
