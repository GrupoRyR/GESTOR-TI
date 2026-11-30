<?php

namespace Tests\Feature\GestionIa;

use App\Models\AppRequest;
use App\Models\AppRequestMessage;
use App\Models\AuditEntry;
use App\Models\GestionIaToken;
use App\Models\TrackedApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * G3: the hub's bridge API (/api/v1/gestion-ia/bridge, contract 1.2) and `php artisan gestion-ia:token --bridge`.
 * Token scope (only the bridge token, never a project one), HTTPS and limits as in 1.0, what the coordinator may do with a
 * request (list, read, ask, classify, develop, reject), the `por_autorizar` lock (the bridge never leaves it and never
 * authorizes) and the privacy of every response (roles, refs, states, texts and Tracker links only). Invented data only.
 */
class GestionIaBridgeApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://tracker.example.test/api/v1/gestion-ia/bridge';

    private TrackedApp $cartera;

    private TrackedApp $otra;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['gestion_ia.require_https' => true]);

        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
        $this->otra = TrackedApp::factory()->create(['code' => 'APP-62', 'name' => 'Portal de proveedores']);
        [$this->token] = GestionIaToken::issueBridge('Puente del centro');
    }

    /** @param array<string, mixed> $data */
    private function api(string $method, string $path, array $data = [], ?string $token = null, bool $https = true): TestResponse
    {
        $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.($token ?? $this->token)];
        $url = ($https ? self::BASE : str_replace('https://', 'http://', self::BASE)).$path;

        return $this->withHeaders($headers)->json($method, $url, $data, $https ? ['HTTPS' => 'on'] : []);
    }

    private function request(string $status, ?TrackedApp $app = null, array $extra = []): AppRequest
    {
        return AppRequest::factory()->for($app ?? $this->cartera, 'app')->create($extra + [
            'status' => $status,
            'requester_name' => 'Andrés Pineda',
            'requester_object_id' => 'aaaaaaaa-0000-4000-8000-000000000042',
            // The area approver approved it (the bridge sees nothing else); one still waiting has no approval.
            'approved_at' => $status === AppRequest::STATUS_TO_APPROVE ? null : now(),
        ]);
    }

    // ---- Authentication -----------------------------------------------------------------------------------------------

    public function test_only_the_bridge_token_opens_the_bridge(): void
    {
        [$project] = GestionIaToken::issueForApp($this->cartera, 'Coordinador');
        $revoked = GestionIaToken::issueBridge('Viejo');
        $revoked[1]->revoke();

        $this->api('GET', '/requests', [], $project)->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        $this->api('GET', '/requests', [], $revoked[0])->assertStatus(401);
        $this->api('GET', '/requests', [], 'trk_gia_'.str_repeat('A', 64))->assertStatus(401);
        $this->api('GET', '/requests', [], 'nada')->assertStatus(401);
        $this->api('GET', '/requests')->assertOk();
    }

    public function test_the_bridge_token_cannot_reach_the_project_routes(): void
    {
        $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
            ->json('GET', 'https://tracker.example.test/api/v1/gestion-ia/deployments/x1', [], ['HTTPS' => 'on'])
            ->assertStatus(401);
    }

    public function test_plain_http_is_refused_before_the_token_is_read(): void
    {
        $this->api('GET', '/requests', [], null, false)->assertStatus(403)->assertJsonPath('error.code', 'https_required');
    }

    public function test_the_token_is_limited_to_60_requests_a_minute(): void
    {
        $id = GestionIaToken::query()->where('scope', 'bridge')->value('id');
        RateLimiter::clear('gestion-ia-token:'.$id);
        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit('gestion-ia-token:'.$id, 60);
        }

        $this->api('GET', '/requests')->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
    }

    // ---- Reading ------------------------------------------------------------------------------------------------------

    public function test_the_list_has_the_requests_in_study_filterable_by_app(): void
    {
        $study = $this->request(AppRequest::STATUS_STUDY, null, ['title' => 'En estudio de cartera']);
        AppRequestMessage::query()->forceCreate(['app_request_id' => $study->id, 'side' => 'coordinator', 'body' => '¿Activos?']);
        AppRequestMessage::query()->forceCreate(['app_request_id' => $study->id, 'side' => 'requester', 'author_name' => 'Andrés Pineda', 'body' => 'Solo activos.']);
        $this->request(AppRequest::STATUS_TO_APPROVE, null, ['title' => 'Sin aprobar']);
        $this->request(AppRequest::STATUS_STUDY, $this->otra, ['title' => 'De la otra app']);

        $all = $this->api('GET', '/requests')->assertOk();
        $this->assertEqualsCanonicalizing(['En estudio de cartera', 'De la otra app'], array_column($all->json('data'), 'title'));

        $mine = $this->api('GET', '/requests?app=APP-61')->assertOk();
        $this->assertSame(['En estudio de cartera'], array_column($mine->json('data'), 'title'));
        $this->assertTrue($mine->json('data.0.answered'));
        $this->assertSame('APP-61', $mine->json('data.0.app'));

        $this->api('GET', '/requests?status=por_aprobar')->assertStatus(422);
        $this->api('GET', '/requests?status=otra')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->api('GET', '/requests?app=APP-999')->assertOk()->assertJsonPath('data', []);
    }

    public function test_responses_carry_no_names_e_mails_or_image_bytes(): void
    {
        $request = $this->request(AppRequest::STATUS_STUDY, null, [
            'requester_role_key' => 'analista-cartera',
            'image_path' => 'corrections/1/abcdef.png',
            'image_mime' => 'image/png',
            'approved_by_name' => 'Laura Méndez',
            'approved_at' => now(),
        ]);
        AppRequestMessage::query()->forceCreate(['app_request_id' => $request->id, 'side' => 'requester', 'author_name' => 'Andrés Pineda', 'body' => 'Detalle']);

        $response = $this->api('GET', '/requests/'.$request->ref)->assertOk();
        $body = (string) $response->getContent();

        foreach (['Andrés', 'Pineda', 'Laura', 'Méndez', '@', 'aaaaaaaa-0000', 'corrections/', 'abcdef', 'base64'] as $private) {
            $this->assertStringNotContainsString($private, $body, $private);
        }
        $response->assertJsonPath('data.ref', $request->ref)
            ->assertJsonPath('data.requester_role', 'analista-cartera')
            ->assertJsonPath('data.approved', true)
            ->assertJsonPath('data.image_url', route('gestion-ia.requests.image', $request->id))
            ->assertJsonPath('data.tracker_url', route('gestion-ia.requests.show', $request->id))
            ->assertJsonPath('data.messages.0.side', 'requester')
            ->assertJsonPath('data.messages.0.body', 'Detalle');
        $this->assertSame(['side', 'body', 'at'], array_keys($response->json('data.messages.0')));
    }

    public function test_an_unknown_or_malformed_ref_is_a_404(): void
    {
        $this->api('GET', '/requests/S-ZZZZZZZZZZ')->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->api('GET', '/requests/42')->assertNotFound();
        $this->api('POST', '/requests/S-ZZZZZZZZZZ/questions', ['body' => 'Hola'])->assertNotFound();
    }

    // ---- Questions ----------------------------------------------------------------------------------------------------

    public function test_a_question_moves_the_request_to_con_preguntas(): void
    {
        $request = $this->request(AppRequest::STATUS_STUDY);

        $this->api('POST', '/requests/'.$request->ref.'/questions', ['body' => '¿Incluye los asesores inactivos?'])
            ->assertOk()->assertJsonPath('data.status', 'con_preguntas')
            ->assertJsonPath('data.messages.0.side', 'coordinator');
        $this->api('POST', '/requests/'.$request->ref.'/questions', ['body' => 'Y otra pregunta'])->assertOk();

        $this->assertSame(AppRequest::STATUS_QUESTIONS, $request->fresh()->status);
        $this->assertSame(2, AppRequestMessage::query()->where('side', 'coordinator')->count());
        $labels = AuditEntry::query()->where('auditable_type', $request->getMorphClass())->pluck('actor_label')->unique()->all();
        $this->assertSame(['Gestión IA (puente)'], $labels);
        $this->assertSame('api', AuditEntry::query()->where('event', 'asked')->value('channel'));
    }

    public function test_a_question_needs_a_text_and_a_state_that_allows_it(): void
    {
        $waiting = $this->request(AppRequest::STATUS_TO_APPROVE);
        $study = $this->request(AppRequest::STATUS_STUDY);

        $this->api('POST', '/requests/'.$study->ref.'/questions', ['body' => ''])->assertStatus(422);
        $this->api('POST', '/requests/'.$study->ref.'/questions', ['body' => str_repeat('a', 2001)])->assertStatus(422);
        $this->api('POST', '/requests/'.$waiting->ref.'/questions', ['body' => 'Hola'])->assertNotFound();
        $this->api('POST', '/requests/'.$study->ref.'/state', ['status' => 'en_desarrollo'])
            ->assertStatus(409)->assertJsonPath('error.code', 'transition_not_allowed');
        $this->assertSame(0, AppRequestMessage::query()->count());
    }

    // ---- Risk and state -----------------------------------------------------------------------------------------------

    public function test_high_risk_waits_for_the_owner_and_low_risk_goes_to_development(): void
    {
        $high = $this->request(AppRequest::STATUS_STUDY);
        $low = $this->request(AppRequest::STATUS_STUDY);

        $this->api('POST', '/requests/'.$high->ref.'/risk', ['risk' => 'alto', 'class' => 'permisos'])
            ->assertOk()->assertJsonPath('data.status', 'por_autorizar')->assertJsonPath('data.risk', 'alto')->assertJsonPath('data.risk_class', 'permisos');
        $this->api('POST', '/requests/'.$low->ref.'/risk', ['risk' => 'bajo', 'class' => 'pantallas'])
            ->assertOk()->assertJsonPath('data.status', 'en_desarrollo');
    }

    public function test_the_risk_class_must_belong_to_the_risk(): void
    {
        $request = $this->request(AppRequest::STATUS_STUDY);

        $this->api('POST', '/requests/'.$request->ref.'/risk', ['risk' => 'bajo', 'class' => 'permisos'])->assertStatus(422);
        $this->api('POST', '/requests/'.$request->ref.'/risk', ['risk' => 'medio', 'class' => 'pantallas'])->assertStatus(422);
        $this->api('POST', '/requests/'.$request->ref.'/risk', ['risk' => 'alto'])->assertStatus(422);
        $this->assertSame(AppRequest::STATUS_STUDY, $request->fresh()->status);
    }

    public function test_the_bridge_never_takes_a_request_out_of_por_autorizar(): void
    {
        $locked = $this->request(AppRequest::STATUS_TO_AUTHORIZE, null, ['risk' => 'alto', 'risk_class' => 'dinero']);
        $path = '/requests/'.$locked->ref;

        $this->api('POST', $path.'/state', ['status' => 'en_desarrollo'])->assertStatus(409);
        $this->api('POST', $path.'/state', ['status' => 'rechazada', 'reason' => 'No'])->assertStatus(409);
        $this->api('POST', $path.'/risk', ['risk' => 'bajo', 'class' => 'pantallas'])->assertStatus(409);
        $this->api('POST', $path.'/questions', ['body' => '¿Seguro?'])->assertStatus(409);
        $this->api('POST', $path.'/authorize')->assertNotFound();
        $this->api('POST', $path.'/state', ['status' => 'por_autorizar'])->assertStatus(422);

        $fresh = $locked->fresh();
        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $fresh->status);
        $this->assertSame('alto', $fresh->risk);
        $this->assertNull($fresh->authorized_at);
    }

    public function test_development_needs_a_low_or_authorized_risk(): void
    {
        $unclassified = $this->request(AppRequest::STATUS_STUDY);
        $authorized = $this->request(AppRequest::STATUS_STUDY, null, ['risk' => 'alto', 'risk_class' => 'permisos', 'authorized_at' => now()]);

        $this->api('POST', '/requests/'.$unclassified->ref.'/state', ['status' => 'en_desarrollo'])->assertStatus(409);
        $this->api('POST', '/requests/'.$authorized->ref.'/state', ['status' => 'en_desarrollo'])->assertOk()->assertJsonPath('data.status', 'en_desarrollo');
    }

    public function test_classifying_again_as_high_asks_the_owner_again(): void
    {
        $request = $this->request(AppRequest::STATUS_STUDY, null, ['risk' => 'alto', 'risk_class' => 'permisos', 'authorized_at' => now()]);

        $this->api('POST', '/requests/'.$request->ref.'/risk', ['risk' => 'alto', 'class' => 'dinero'])->assertOk()->assertJsonPath('data.authorized', false);
        $this->assertNull($request->fresh()->authorized_at);
    }

    public function test_a_rejection_needs_a_reason(): void
    {
        $request = $this->request(AppRequest::STATUS_QUESTIONS);

        $this->api('POST', '/requests/'.$request->ref.'/state', ['status' => 'rechazada'])->assertStatus(422);
        $this->api('POST', '/requests/'.$request->ref.'/state', ['status' => 'rechazada', 'reason' => 'Ya existe en el informe del mes.'])
            ->assertOk()->assertJsonPath('data.status', 'rechazada')
            ->assertJsonPath('data.rejection.by', 'coordinador')
            ->assertJsonPath('data.rejection.reason', 'Ya existe en el informe del mes.');
    }

    public function test_deployed_and_final_requests_cannot_be_moved_by_the_bridge(): void
    {
        foreach ([AppRequest::STATUS_DEPLOYED, AppRequest::STATUS_VERIFIED, AppRequest::STATUS_REJECTED] as $status) {
            $request = $this->request($status, null, ['risk' => 'bajo', 'risk_class' => 'pantallas']);
            $this->api('POST', '/requests/'.$request->ref.'/state', ['status' => 'en_desarrollo'])->assertStatus(409);
            $this->api('POST', '/requests/'.$request->ref.'/state', ['status' => 'rechazada', 'reason' => 'No'])->assertStatus(409);
            $this->assertSame($status, $request->fresh()->status);
        }
    }

    // ---- The token command --------------------------------------------------------------------------------------------

    public function test_the_command_makes_one_bridge_token_printed_once(): void
    {
        GestionIaToken::query()->delete();

        $this->assertSame(0, Artisan::call('gestion-ia:token', ['--bridge' => true, '--name' => 'Puente del centro']));
        $output = Artisan::output();
        $this->assertSame(1, preg_match('/trk_gia_[A-Za-z0-9_-]{64}(?![A-Za-z0-9_-])/', $output, $m));

        $token = GestionIaToken::query()->sole();
        $this->assertSame(GestionIaToken::SCOPE_BRIDGE, $token->scope);
        $this->assertNull($token->app_id);
        $this->assertSame(hash('sha256', $m[0]), $token->token_hash);
        $this->assertStringNotContainsString($token->token_hash, $output);

        // A second one is refused while the first is active; after revoking it, a new one is made.
        $this->assertSame(1, Artisan::call('gestion-ia:token', ['--bridge' => true]));
        $this->assertSame(1, GestionIaToken::query()->count());
        $this->assertSame(0, Artisan::call('gestion-ia:token', ['--bridge' => true, '--revoke' => (string) $token->id]));
        $this->assertNotNull($token->fresh()->revoked_at);
        $this->assertSame(0, Artisan::call('gestion-ia:token', ['--bridge' => true]));
        $this->assertSame(1, GestionIaToken::query()->whereNull('revoked_at')->count());
    }

    public function test_the_command_keeps_bridge_and_project_tokens_apart(): void
    {
        [, $project] = GestionIaToken::issueForApp($this->cartera, 'Coordinador');
        $bridge = GestionIaToken::query()->where('scope', 'bridge')->sole();

        $this->assertSame(1, Artisan::call('gestion-ia:token', ['app-code' => 'APP-61', '--bridge' => true]));
        $this->assertSame(1, Artisan::call('gestion-ia:token', ['--bridge' => true, '--revoke' => (string) $project->id]));
        $this->assertSame(1, Artisan::call('gestion-ia:token', ['app-code' => 'APP-61', '--revoke' => (string) $bridge->id]));
        $this->assertSame(1, Artisan::call('gestion-ia:token', []));
        $this->assertNull($project->fresh()->revoked_at);
        $this->assertNull($bridge->fresh()->revoked_at);
    }
}
