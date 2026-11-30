<?php

namespace Tests\Feature\GestionIa;

use App\Mail\GestionIa\RequestNotifier;
use App\Models\AppRequest;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\DeploymentCheck;
use App\Models\GestionIaToken;
use App\Models\OutboundEmail;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\PanelViewer;
use App\Support\GestionIa\ReceiveDeployment;
use App\Support\GestionIa\RequestFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G4 U2: request notices (kind gia_request). The app's approvers hear about `por_aprobar`, the requester about
 * `con_preguntas`, `rechazada`, `desplegada` and `verificada`, the owner (every admin) about `por_autorizar`; no other
 * state e-mails anyone. One e-mail per transition (a second round of questions is a new one, a retry is not). Calls arrive
 * on hosts other than APP_URL, so the links prove where they come from. Invented data only.
 */
class GestionIaRequestNoticeTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private const APP_URL = 'https://tracker.example.test';

    private const HOST = 'https://panel-host.example.test';

    private const BRIDGE = 'https://api-host.example.test/api/v1/gestion-ia/bridge';

    private TrackedApp $cartera;

    private Company $segurex;

    private ProjectRole $gerente;

    private ProjectRole $analista;

    private string $bridge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        Queue::fake();
        Storage::fake('local');
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['app.url' => self::APP_URL, 'gestion_ia.require_https' => true]);

        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $otra = TrackedApp::factory()->create(['code' => 'APP-62', 'name' => 'Portal de proveedores']);

        User::factory()->admin()->create(['name' => 'Admin Uno', 'email' => 'admin1@example.test']);
        User::factory()->admin()->create(['name' => 'Admin Dos', 'email' => 'admin2@example.test']);
        User::factory()->gerencia()->create(['name' => 'Gerencia Uno', 'email' => 'gerencia@example.test']);

        $this->gerente = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'gerente-cartera', 'name' => 'Gerente de cartera', 'is_approver' => true]);
        $this->analista = ProjectRole::factory()->for($this->cartera, 'app')->create(['key' => 'analista-cartera', 'name' => 'Analista de cartera']);
        $foreign = ProjectRole::factory()->for($otra, 'app')->create(['key' => 'jefe-compras', 'name' => 'Jefe de compras', 'is_approver' => true]);

        $this->member($this->gerente, 'Laura Méndez', 'laura@example.test');
        $this->member($this->gerente, 'Marta Ruiz', 'Marta@Example.test');
        $this->member($this->analista, 'Andrés Pineda', 'andres@example.test');
        $this->member($this->analista, 'Sara Gil', 'sara@example.test');
        $this->member($foreign, 'Otro Jefe', 'otro@example.test');

        [$this->bridge] = GestionIaToken::issueBridge('Puente del centro');
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function member(ProjectRole $role, string $name, string $email): ProjectRoleMember
    {
        return ProjectRoleMember::factory()->for($role, 'role')->create(['name' => $name, 'email' => $email]);
    }

    private function objectId(string $email): string
    {
        return 'aaaaaaaa-0000-4000-8000-'.substr(md5(strtolower($email)), 0, 12);
    }

    private function asMember(string $email, string $name): void
    {
        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => $email,
            'name' => $name,
            'tenant_id' => $this->segurex->tenant_id,
            'object_id' => $this->objectId($email),
            'started_at' => now()->getTimestamp(),
        ]]);
    }

    /** @param array<string, mixed> $data */
    private function api(string $method, string $path, array $data = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->bridge])
            ->json($method, self::BRIDGE.$path, $data, ['HTTPS' => 'on']);
    }

    /** @param array<string, mixed> $extra */
    private function fileAs(string $email, string $name, array $extra = []): AppRequest
    {
        $this->asMember($email, $name);
        $this->post(self::HOST.route('gestion-ia.panel.requests.store', 'APP-61', false), $extra + [
            'title' => 'Aviso cuando un cliente pasa a más de 90 días',
            'need' => 'Que la app me avise cuando un cliente pasa a más de 90 días.',
            'purpose' => 'Para llamar al cliente esa misma semana.',
        ])->assertRedirect();

        return AppRequest::query()->latest('id')->firstOrFail();
    }

    /** Andrés's request, stored directly in a state the area approver already approved. */
    private function andres(string $status, array $extra = []): AppRequest
    {
        $member = ProjectRoleMember::query()->where('email', 'andres@example.test')->sole();

        return AppRequest::factory()->for($this->cartera, 'app')->create($extra + [
            'status' => $status,
            'requester_member_id' => $member->id,
            'requester_role_id' => $this->analista->id,
            'requester_role_key' => 'analista-cartera',
            'requester_name' => 'Andrés Pineda',
            'requester_tenant_id' => $this->segurex->tenant_id,
            'requester_object_id' => $this->objectId('andres@example.test'),
            'title' => 'Aviso de mora',
            'approved_at' => now(),
            'approved_by_name' => 'Laura Méndez',
        ]);
    }

    /** @return list<string> */
    private function recipients(?AppRequest $request = null): array
    {
        return OutboundEmail::query()
            ->where('kind', OutboundEmail::KIND_GIA_REQUEST)
            ->when($request !== null, fn ($query) => $query->where('dedupe_key', 'like', 'request:'.$request->id.':%'))
            ->orderBy('recipient')->orderBy('id')->pluck('recipient')->all();
    }

    private function last(string $recipient): OutboundEmail
    {
        return OutboundEmail::query()->where('kind', OutboundEmail::KIND_GIA_REQUEST)->where('recipient', $recipient)->latest('id')->firstOrFail();
    }

    private function assertNoPeople(string $html): void
    {
        foreach (['Andrés Pineda', 'andres@example.test', 'Laura Méndez', 'laura@example.test', 'Marta Ruiz', 'marta@example.test', 'Sara Gil', 'Admin Uno', 'Admin Dos'] as $person) {
            $this->assertStringNotContainsString($person, $html, $person);
            $this->assertStringNotContainsString(e($person), $html, $person);
        }
    }

    private function firstLink(string $html): string
    {
        preg_match('/<a [^>]*href="([^"]+)"/', $html, $match);

        return $match[1];
    }

    // ---- por_aprobar -------------------------------------------------------------------------------------------------

    public function test_a_filed_request_e_mails_this_apps_approvers_only(): void
    {
        $request = $this->fileAs('andres@example.test', 'Andrés Pineda');
        $this->assertSame(AppRequest::STATUS_TO_APPROVE, $request->status);

        $this->assertSame(['laura@example.test', 'marta@example.test'], $this->recipients());
        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertSame(OutboundEmail::KIND_GIA_REQUEST, $row->kind);
            $this->assertMatchesRegularExpression('/^request:'.$request->id.':por_aprobar:\d+$/', $row->dedupe_key);
            $this->assertSame('Solicitud por aprobar en Gestor de Cartera · '.$request->ref, $row->subject);
            $this->assertSame(['X-Tracker-Kind' => 'gia_request', 'X-Tracker-App' => 'APP-61'], $row->headers);
        }

        $html = $this->last('laura@example.test')->body_html;
        $this->assertStringContainsString(e('Aviso cuando un cliente pasa a más de 90 días'), $html);
        $this->assertStringContainsString(e('Que la app me avise cuando un cliente pasa a más de 90 días.'), $html);
        $this->assertStringContainsString('Analista de cartera', $html);
        $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/panel/APP-61/aprobar"', $html);
        $this->assertNoPeople($html);
    }

    public function test_the_approvers_own_request_e_mails_nobody(): void
    {
        $request = $this->fileAs('laura@example.test', 'Laura Méndez');

        $this->assertSame(AppRequest::STATUS_STUDY, $request->status);
        $this->assertSame([], $this->recipients());
    }

    public function test_the_requesters_own_address_is_left_out_of_the_approvers(): void
    {
        $laura = ProjectRoleMember::query()->where('email', 'laura@example.test')->sole();
        $request = AppRequest::factory()->for($this->cartera, 'app')->create(['status' => AppRequest::STATUS_NEW, 'requester_member_id' => $laura->id]);

        DB::transaction(fn () => RequestFlow::move($request, AppRequest::STATUS_TO_APPROVE, RequestFlow::REQUESTER));

        $this->assertSame(['marta@example.test'], $this->recipients());
    }

    // ---- The requester's states --------------------------------------------------------------------------------------

    public function test_each_round_of_questions_e_mails_the_requester_again(): void
    {
        $request = $this->andres(AppRequest::STATUS_STUDY);

        $this->api('POST', '/requests/'.$request->ref.'/questions', ['body' => '¿Incluye los asesores inactivos?'])->assertOk();
        $this->api('POST', '/requests/'.$request->ref.'/questions', ['body' => '¿Y los clientes en cobro jurídico?'])->assertOk();

        $this->assertSame(['andres@example.test', 'andres@example.test'], $this->recipients());
        $rows = OutboundEmail::query()->orderBy('id')->get();
        $this->assertNotSame($rows[0]->dedupe_key, $rows[1]->dedupe_key);
        $this->assertSame('Preguntas sobre tu solicitud '.$request->ref.' · Gestor de Cartera', $rows[0]->subject);
        $this->assertStringContainsString(e('¿Incluye los asesores inactivos?'), $rows[0]->body_html);
        $this->assertStringContainsString(e('¿Y los clientes en cobro jurídico?'), $rows[1]->body_html);
        $this->assertStringNotContainsString(e('¿Y los clientes en cobro jurídico?'), $rows[0]->body_html);
        $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/panel/APP-61/solicitudes/'.$request->ref.'"', $rows[0]->body_html);
        $this->assertNoPeople($rows[0]->body_html);
    }

    public function test_every_way_to_reject_tells_the_requester_the_reason(): void
    {
        $byApprover = $this->fileAs('andres@example.test', 'Andrés Pineda');
        OutboundEmail::query()->delete();
        $this->asMember('laura@example.test', 'Laura Méndez');
        $this->post(route('gestion-ia.panel.approvals.reject', ['app' => 'APP-61', 'ref' => $byApprover->ref]), ['reason' => 'Ya existe en el informe semanal.'])->assertRedirect();
        $this->assertSame(['andres@example.test'], $this->recipients($byApprover));
        $this->assertStringContainsString('Ya existe en el informe semanal.', $this->last('andres@example.test')->body_html);
        $this->assertSame('Tu solicitud '.$byApprover->ref.' de Gestor de Cartera fue rechazada', $this->last('andres@example.test')->subject);

        $byBridge = $this->andres(AppRequest::STATUS_STUDY);
        $this->api('POST', '/requests/'.$byBridge->ref.'/state', ['status' => 'rechazada', 'reason' => 'Lo cubre otra app.'])->assertOk();
        $this->assertSame(['andres@example.test'], $this->recipients($byBridge));
        $this->assertStringContainsString('Lo cubre otra app.', $this->last('andres@example.test')->body_html);

        $byOwner = $this->andres(AppRequest::STATUS_TO_AUTHORIZE, ['risk' => AppRequest::RISK_HIGH, 'risk_class' => 'permisos']);
        $this->signIn(User::query()->where('email', 'admin1@example.test')->sole(), $this->segurex);
        $this->put(route('gestion-ia.requests.reject', $byOwner->id), ['reason' => 'Toca datos de nómina.'])->assertRedirect();
        $this->assertSame(['andres@example.test'], $this->recipients($byOwner));
        $html = $this->last('andres@example.test')->body_html;
        $this->assertStringContainsString(e('Toca datos de nómina.'), $html);
        $this->assertNoPeople($html);
    }

    public function test_a_delivered_then_verified_request_tells_the_requester_twice_and_a_replay_adds_nothing(): void
    {
        $request = $this->andres(AppRequest::STATUS_DEVELOPMENT);
        $record = [
            'id' => '20261127-1530-cartera-b1c2b2e', 'office' => 'cartera', 'date' => '2026-11-27T20:30:00Z',
            'version' => 'b1c2b2e', 'previous' => '6a9323c', 'prs' => [96], 'url' => 'https://cartera.example.test', 'result' => 'ok',
            'summary' => 'Aviso de mora', 'qa_before' => ['tests' => 'ok'], 'qa_after' => ['smoke' => 'ok'], 'changes' => 'Aviso de mora.',
            'technical_report' => 'Pruebas en verde.',
            'audiences' => [], 'checks' => [], 'requests' => [$request->ref],
        ];

        app(ReceiveDeployment::class)->handle($this->cartera, $record);
        app(ReceiveDeployment::class)->handle($this->cartera, $record);

        $this->assertSame(AppRequest::STATUS_DEPLOYED, $request->fresh()->status);
        $this->assertSame(['andres@example.test'], $this->recipients());
        $deployed = $this->last('andres@example.test');
        $this->assertSame('Tu solicitud '.$request->ref.' ya está en Gestor de Cartera: pruébala', $deployed->subject);
        $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/panel/APP-61/solicitudes/'.$request->ref.'"', $deployed->body_html);

        $check = DeploymentCheck::query()->where('app_request_id', $request->id)->sole();
        $this->asMember('andres@example.test', 'Andrés Pineda');
        $this->post(route('gestion-ia.panel.checks.pass', ['app' => 'APP-61', 'checkId' => $check->id]))->assertRedirect();

        $this->assertSame(AppRequest::STATUS_VERIFIED, $request->fresh()->status);
        $this->assertSame(['andres@example.test', 'andres@example.test'], $this->recipients());
        $this->assertSame('Tu solicitud '.$request->ref.' de Gestor de Cartera quedó verificada', $this->last('andres@example.test')->subject);
    }

    public function test_without_a_member_the_requesters_user_address_is_used(): void
    {
        $user = User::factory()->create(['name' => 'Usuario Lector', 'email' => 'Usuario@Example.test']);
        $request = $this->andres(AppRequest::STATUS_STUDY, ['requester_member_id' => null, 'requester_user_id' => $user->id]);

        $this->api('POST', '/requests/'.$request->ref.'/state', ['status' => 'rechazada', 'reason' => 'No aplica.'])->assertOk();

        $this->assertSame(['usuario@example.test'], $this->recipients());
        $this->assertStringNotContainsString('Usuario Lector', $this->last('usuario@example.test')->body_html);
    }

    public function test_a_request_without_any_address_e_mails_nobody(): void
    {
        $request = $this->andres(AppRequest::STATUS_STUDY, ['requester_member_id' => null, 'requester_user_id' => null]);

        $this->api('POST', '/requests/'.$request->ref.'/state', ['status' => 'rechazada', 'reason' => 'No aplica.'])->assertOk();

        $this->assertSame(AppRequest::STATUS_REJECTED, $request->fresh()->status);
        $this->assertSame([], $this->recipients());
    }

    // ---- por_autorizar and the silent states ------------------------------------------------------------------------

    public function test_a_high_risk_request_tells_the_owner_with_a_link_to_b3_only(): void
    {
        $request = $this->andres(AppRequest::STATUS_STUDY);

        $this->api('POST', '/requests/'.$request->ref.'/risk', ['risk' => 'alto', 'class' => 'permisos'])->assertOk();

        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $request->fresh()->status);
        $this->assertSame(['admin1@example.test', 'admin2@example.test'], $this->recipients());
        $row = $this->last('admin2@example.test');
        $this->assertSame('Solicitud por autorizar en Gestor de Cartera · '.$request->ref, $row->subject);
        $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/solicitudes/'.$request->id.'"', $row->body_html);
        $this->assertStringContainsString('inicia sesión', $row->body_html);
        $this->assertStringContainsString('«Autorizar»', $row->body_html);
        $this->assertStringContainsString('permisos', $row->body_html);
        $this->assertStringNotContainsString('/autorizar', $row->body_html);
        $this->assertNoPeople($row->body_html);
    }

    public function test_the_other_states_e_mail_nobody(): void
    {
        $filed = $this->fileAs('andres@example.test', 'Andrés Pineda');
        OutboundEmail::query()->delete();

        // por_aprobar -> en_estudio (approved)
        $this->asMember('laura@example.test', 'Laura Méndez');
        $this->post(route('gestion-ia.panel.approvals.approve', ['app' => 'APP-61', 'ref' => $filed->ref]))->assertRedirect();
        // en_estudio -> en_desarrollo (low risk)
        $this->api('POST', '/requests/'.$filed->ref.'/risk', ['risk' => 'bajo', 'class' => 'pantallas'])->assertOk();
        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $filed->fresh()->status);

        // con_preguntas -> en_estudio (answered), por_autorizar -> en_desarrollo (authorized)
        $asked = $this->andres(AppRequest::STATUS_QUESTIONS);
        $this->asMember('andres@example.test', 'Andrés Pineda');
        $this->post(route('gestion-ia.panel.requests.answer', ['app' => 'APP-61', 'ref' => $asked->ref]), ['body' => 'Solo los activos.'])->assertRedirect();
        $this->assertSame(AppRequest::STATUS_STUDY, $asked->fresh()->status);

        $high = $this->andres(AppRequest::STATUS_TO_AUTHORIZE, ['risk' => AppRequest::RISK_HIGH, 'risk_class' => 'permisos']);
        $this->signIn(User::query()->where('email', 'admin1@example.test')->sole(), $this->segurex);
        $this->put(route('gestion-ia.requests.authorize', $high->id))->assertRedirect();
        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $high->fresh()->status);

        $this->assertSame([], $this->recipients());
    }

    // ---- Idempotency, the transaction and rendering ------------------------------------------------------------------

    public function test_a_retried_notifier_enqueues_nothing_new(): void
    {
        $request = $this->andres(AppRequest::STATUS_STUDY);
        $this->api('POST', '/requests/'.$request->ref.'/questions', ['body' => '¿Incluye los inactivos?'])->assertOk();
        $this->assertSame(1, OutboundEmail::query()->count());

        $entry = AuditEntry::query()->where('event', 'moved')->latest('id')->firstOrFail();
        $this->assertSame([], app(RequestNotifier::class)->notify($request->fresh(), (int) $entry->id));
        $this->assertSame(1, OutboundEmail::query()->count());

        // A bridge call that is refused changes nothing and e-mails nobody.
        $this->api('POST', '/requests/'.$request->ref.'/risk', ['risk' => 'bajo', 'class' => 'pantallas'])->assertStatus(409);
        $this->assertSame(1, OutboundEmail::query()->count());
    }

    public function test_nothing_is_enqueued_when_the_transition_rolls_back(): void
    {
        $request = $this->andres(AppRequest::STATUS_STUDY);

        try {
            DB::transaction(function () use ($request): void {
                RequestFlow::move($request, AppRequest::STATUS_TO_AUTHORIZE, RequestFlow::BRIDGE, ['risk' => AppRequest::RISK_HIGH, 'risk_class' => 'permisos']);
                $this->assertSame(2, OutboundEmail::query()->count());

                throw new RuntimeException('forced failure after the notifier');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('forced failure after the notifier', $e->getMessage());
        }

        $this->assertSame(AppRequest::STATUS_STUDY, $request->fresh()->status);
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_a_render_failure_is_logged_by_class_and_never_blocks_the_transition(): void
    {
        Log::spy();
        View::composer('emails.gestion-ia.request', fn () => throw new RuntimeException('secret detail andres@example.test'));
        $request = $this->andres(AppRequest::STATUS_STUDY);

        $this->api('POST', '/requests/'.$request->ref.'/state', ['status' => 'rechazada', 'reason' => 'No aplica.'])->assertOk();

        $this->assertSame(AppRequest::STATUS_REJECTED, $request->fresh()->status);
        $this->assertSame(0, OutboundEmail::query()->count());
        Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context): bool {
            $this->assertStringNotContainsString('andres@example.test', json_encode($context));

            return ($context['exception'] ?? null) === RuntimeException::class;
        })->atLeast()->once();
    }

    public function test_request_texts_are_escaped(): void
    {
        $evil = '<script>alert(1)</script><a href="https://evil.example.test">x</a>';
        $filed = $this->fileAs('andres@example.test', 'Andrés Pineda', ['title' => 'T '.$evil, 'need' => 'N '.$evil, 'purpose' => 'P '.$evil]);
        $asked = $this->andres(AppRequest::STATUS_STUDY, ['title' => 'T '.$evil]);
        $this->api('POST', '/requests/'.$asked->ref.'/questions', ['body' => 'Q '.$evil])->assertOk();
        $rejected = $this->andres(AppRequest::STATUS_STUDY, ['title' => 'T '.$evil]);
        $this->api('POST', '/requests/'.$rejected->ref.'/state', ['status' => 'rechazada', 'reason' => 'R '.$evil])->assertOk();
        $high = $this->andres(AppRequest::STATUS_STUDY, ['title' => 'T '.$evil, 'need' => 'N '.$evil]);
        $this->api('POST', '/requests/'.$high->ref.'/risk', ['risk' => 'alto', 'class' => 'permisos'])->assertOk();

        $this->assertSame(6, OutboundEmail::query()->count());
        $this->assertNotNull($filed->id);
        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertStringNotContainsString('<script', $row->body_html);
            $this->assertStringNotContainsString('href="https://evil', $row->body_html);
            $this->assertStringContainsString('&lt;script&gt;', $row->body_html);
            $this->assertStringNotContainsString('<script', $row->subject);

            preg_match_all('/href="([^"]*)"/', $row->body_html, $links);
            $this->assertNotEmpty($links[1]);
            foreach ($links[1] as $link) {
                $this->assertStringStartsWith(self::APP_URL.'/', $link);
            }
            $this->assertStringNotContainsString('panel-host.example.test', $row->body_html);
            $this->assertStringNotContainsString('api-host.example.test', $row->body_html);
        }
    }

    // ---- A link never authorizes -------------------------------------------------------------------------------------

    public function test_a_get_on_each_e_mailed_link_changes_nothing_and_the_bridge_token_reaches_none(): void
    {
        $filed = $this->fileAs('andres@example.test', 'Andrés Pineda');
        $asked = $this->andres(AppRequest::STATUS_STUDY, ['title' => 'Pregunta privada']);
        $this->api('POST', '/requests/'.$asked->ref.'/questions', ['body' => '¿Incluye los inactivos?'])->assertOk();
        $high = $this->andres(AppRequest::STATUS_STUDY, ['title' => 'Permiso privado']);
        $this->api('POST', '/requests/'.$high->ref.'/risk', ['risk' => 'alto', 'class' => 'permisos'])->assertOk();

        $approvals = $this->firstLink($this->last('laura@example.test')->body_html);
        $panel = $this->firstLink($this->last('andres@example.test')->body_html);
        $b3 = $this->firstLink($this->last('admin1@example.test')->body_html);
        $this->assertSame(self::APP_URL.'/gestion-ia/panel/APP-61/aprobar', $approvals);
        $this->assertSame(self::APP_URL.'/gestion-ia/panel/APP-61/solicitudes/'.$asked->ref, $panel);
        $this->assertSame(self::APP_URL.'/gestion-ia/solicitudes/'.$high->id, $b3);
        $before = $this->snapshot();

        // The bridge token is not a session: B3 sends to sign-in, the panel shows its sign-in screen and nothing else.
        // The headers of the API calls above stay on the test client: start again as a browser that carries the token.
        $this->flushSession();
        $this->flushHeaders();
        $headers = ['Authorization' => 'Bearer '.$this->bridge];
        $this->withHeaders($headers)->get($b3)->assertRedirect('/login');
        $this->withHeaders($headers)->get($panel)->assertOk()->assertSee('Iniciar sesión')->assertDontSee('Pregunta privada');
        $this->withHeaders($headers)->get($approvals)->assertOk()->assertSee('Iniciar sesión')->assertDontSee('Aviso cuando un cliente');
        $this->assertEquals($before, $this->snapshot());

        $this->flushHeaders();
        $this->asMember('andres@example.test', 'Andrés Pineda');
        $this->get($panel)->assertOk()->assertSee('¿Incluye los inactivos?');
        $this->asMember('laura@example.test', 'Laura Méndez');
        $this->get($approvals)->assertOk()->assertSee('Aviso cuando un cliente pasa a más de 90 días');
        $this->assertEquals($before, $this->snapshot());

        // Signing in writes its own history entry: the snapshot is taken again once signed in.
        $this->flushSession();
        $this->signIn(User::query()->where('email', 'admin1@example.test')->sole(), $this->segurex);
        $signedIn = $this->snapshot();
        $this->get($b3)->assertOk()->assertSee('Permiso privado');
        $this->assertEquals($signedIn, $this->snapshot());

        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $high->fresh()->status);
        $this->assertNull($high->fresh()->authorized_at);
        $this->assertSame(AppRequest::STATUS_TO_APPROVE, $filed->fresh()->status);
        $this->assertSame(AppRequest::STATUS_QUESTIONS, $asked->fresh()->status);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'requests' => AppRequest::query()->orderBy('id')->get(['id', 'status', 'updated_at', 'approved_at', 'authorized_at', 'authorized_by', 'rejected_at'])->toArray(),
            'audit' => AuditEntry::query()->count(),
            'outbox' => OutboundEmail::query()->count(),
        ];
    }
}
