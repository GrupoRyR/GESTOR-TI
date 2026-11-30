<?php

namespace Tests\Feature\GestionIa;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\GestionIaTask;
use App\Models\GestionIaToken;
use App\Models\Setting;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\BuildsDatabaseErrors;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G4b (contract 1.3): the hub publishes the owner's manual to-dos through the bridge and reads back the Tracker «Hecho»
 * marks. Bridge scope, HTTPS and limits as in 1.2; the bulk upsert, its idempotency and its limits; the «Hecho» flow
 * both ways and the taken confirmation; responses carry counts, ids and times only. Invented tasks only.
 */
class GestionIaBridgeTasksApiTest extends TestCase
{
    use BuildsDatabaseErrors;
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private const BASE = 'https://tracker.example.test/api/v1/gestion-ia/bridge';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['gestion_ia.require_https' => true]);

        [$this->token] = GestionIaToken::issueBridge('Puente del centro');
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    /** @param array<string, mixed> $data */
    private function api(string $method, string $path, array $data = [], ?string $token = null, bool $https = true): TestResponse
    {
        $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.($token ?? $this->token)];
        $url = ($https ? self::BASE : str_replace('https://', 'http://', self::BASE)).$path;

        return $this->withHeaders($headers)->json($method, $url, $data, $https ? ['HTTPS' => 'on'] : []);
    }

    /**
     * An invented task as the hub sends it.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function task(string $id, array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'office' => 'ejemplo',
            'title' => 'Dar el alias SSH del servidor de pruebas',
            'level' => 1,
            'minutes' => 5,
            'unblocks' => 'El primer despliegue de prueba',
            'steps' => ["Abrir una terminal\n  y escribir el comando de ejemplo", 'Copiar el alias en el chat'],
            'why' => 'Sin el alias no hay despliegue de prueba.',
            'status' => 'pending',
        ];
    }

    /** @param list<array<string, mixed>> $tasks */
    private function publish(array $tasks): TestResponse
    {
        return $this->api('PUT', '/tasks', ['tasks' => $tasks]);
    }

    // ---- Authentication -----------------------------------------------------------------------------------------------

    public function test_only_the_bridge_token_reaches_the_task_routes(): void
    {
        [$project] = GestionIaToken::issueForApp(TrackedApp::factory()->create(['code' => 'APP-61']), 'Coordinador');
        $routes = [['PUT', '/tasks', ['tasks' => []]], ['GET', '/tasks/marks', []], ['POST', '/tasks/marks/taken', ['ids' => []]]];

        foreach ($routes as [$method, $path, $body]) {
            $this->withHeaders(['Accept' => 'application/json'])->json($method, self::BASE.$path, $body, ['HTTPS' => 'on'])
                ->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
            $this->api($method, $path, $body, 'trk_gia_'.str_repeat('B', 64))->assertStatus(401);
            $this->api($method, $path, $body, $project)->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
            RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        }

        $this->assertSame(0, GestionIaTask::query()->count());
    }

    public function test_plain_http_is_refused_before_the_token_is_read(): void
    {
        $this->api('PUT', '/tasks', ['tasks' => [$this->task('ejemplo-alias')]], null, false)
            ->assertStatus(403)->assertJsonPath('error.code', 'https_required');
        $this->api('GET', '/tasks/marks', [], null, false)->assertStatus(403);
        $this->api('POST', '/tasks/marks/taken', ['ids' => []], null, false)->assertStatus(403);
        $this->assertSame(0, GestionIaTask::query()->count());
    }

    public function test_the_token_is_limited_to_60_requests_a_minute(): void
    {
        $id = GestionIaToken::query()->where('scope', 'bridge')->value('id');
        RateLimiter::clear('gestion-ia-token:'.$id);
        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit('gestion-ia-token:'.$id, 60);
        }

        $this->publish([$this->task('ejemplo-alias')])->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
        $this->assertSame(0, GestionIaTask::query()->count());
    }

    // ---- Limits -------------------------------------------------------------------------------------------------------

    public function test_at_most_200_tasks_in_one_body(): void
    {
        $tasks = array_map(fn (int $i) => $this->task('ejemplo-'.$i), range(1, 201));

        $this->publish($tasks)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->assertSame(0, GestionIaTask::query()->count());

        $this->publish(array_slice($tasks, 0, 200))->assertOk()->assertExactJson(['created' => 200, 'updated' => 0, 'done' => 0, 'unchanged' => 0]);
    }

    public function test_at_most_20_steps_of_1000_characters(): void
    {
        $steps = fn (int $count) => array_map(fn (int $i) => 'Paso de ejemplo '.$i, range(1, $count));

        $this->publish([$this->task('ejemplo-pasos', ['steps' => $steps(21)])])->assertStatus(422);
        $this->publish([$this->task('ejemplo-largo', ['steps' => [str_repeat('a', 1001)]])])->assertStatus(422);
        $this->publish([$this->task('ejemplo-vacio', ['steps' => ['']])])->assertStatus(422);
        $this->assertSame(0, GestionIaTask::query()->count());

        $this->publish([
            $this->task('ejemplo-pasos', ['steps' => $steps(20)]),
            $this->task('ejemplo-largo', ['steps' => [str_repeat('a', 1000)]]),
            $this->task('ejemplo-sin-pasos', ['steps' => []]),
        ])->assertOk()->assertJsonPath('created', 3);
    }

    /**
     * A raw PUT /tasks body, sent as is.
     *
     * @param  array<string, string>  $server
     */
    private function putRaw(string $body, array $server = []): TestResponse
    {
        return $this->call('PUT', self::BASE.'/tasks', [], [], [], $server + [
            'HTTPS' => 'on',
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ], $body);
    }

    /** A valid body of exactly $bytes bytes: one task, padded with JSON whitespace. */
    private function bodyOf(int $bytes): string
    {
        $json = (string) json_encode(['tasks' => [$this->task('ejemplo-grande')]]);

        return $json.str_repeat(' ', $bytes - strlen($json));
    }

    public function test_a_body_over_one_mebibyte_is_refused_before_it_is_read(): void
    {
        $this->putRaw($this->bodyOf(1_048_577), ['CONTENT_LENGTH' => '1048577'])
            ->assertStatus(413)
            ->assertExactJson(['error' => ['code' => 'payload_too_large', 'message' => 'The body is larger than 1048576 bytes.']]);

        // Without a Content-Length header the body itself is measured.
        $this->putRaw($this->bodyOf(1_048_577))->assertStatus(413)->assertJsonPath('error.code', 'payload_too_large');

        // A header that claims more than the limit is refused even if the body is small.
        $this->putRaw($this->bodyOf(2000), ['CONTENT_LENGTH' => '5000000'])->assertStatus(413);
        $this->assertSame(0, GestionIaTask::query()->count());

        $this->putRaw($this->bodyOf(1_048_576), ['CONTENT_LENGTH' => '1048576'])->assertOk()->assertJsonPath('created', 1);
    }

    public function test_the_largest_normal_list_fits_in_the_body_limit(): void
    {
        // 200 tasks of 3 ordinary steps: what the hub really sends is far below the limit.
        $tasks = array_map(fn (int $i) => $this->task('ejemplo-'.$i), range(1, 200));

        $this->publish($tasks)->assertOk()->assertJsonPath('created', 200);
    }

    public function test_every_field_is_checked_at_its_edge(): void
    {
        $refused = [
            ['level' => 0], ['level' => 4], ['level' => 'uno'],
            ['minutes' => -1], ['minutes' => 1441],
            ['title' => ''], ['title' => str_repeat('t', 201)],
            ['unblocks' => str_repeat('u', 201)],
            ['why' => str_repeat('w', 1001)],
            ['status' => 'cerrada'],
            ['office' => 'Ejemplo Uno'], ['office' => '-ejemplo'], ['office' => str_repeat('o', 41)],
            ['id' => 'Ejemplo_Alias'], ['id' => '-ejemplo'], ['id' => str_repeat('i', 101)], ['id' => '../ejemplo'],
            ['steps' => 'un solo texto'],
            ['otro' => 'campo desconocido'],
        ];

        foreach ($refused as $i => $change) {
            $this->publish([$this->task('ejemplo-'.$i, $change)])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
        $this->api('PUT', '/tasks', [])->assertStatus(422);
        $this->assertSame(0, GestionIaTask::query()->count());

        $this->publish([
            $this->task('ejemplo-1', ['level' => 1, 'minutes' => 0, 'title' => 't', 'unblocks' => null, 'why' => null]),
            $this->task('ejemplo-3', ['level' => 3, 'minutes' => 1440, 'title' => str_repeat('t', 200), 'unblocks' => str_repeat('u', 200), 'why' => str_repeat('w', 1000)]),
            $this->task(str_repeat('i', 100), ['office' => str_repeat('o', 40)]),
            $this->task('0-ejemplo', ['office' => 'centro.sub_1-a']),
        ])->assertOk()->assertJsonPath('created', 4);
    }

    public function test_one_body_cannot_repeat_an_id(): void
    {
        $this->publish([$this->task('ejemplo-alias'), $this->task('ejemplo-alias', ['title' => 'Otro'])])->assertStatus(422);
        $this->assertSame(0, GestionIaTask::query()->count());
    }

    public function test_a_refused_body_changes_nothing_at_all(): void
    {
        $this->publish([$this->task('ejemplo-alias'), $this->task('ejemplo-malo', ['level' => 9])])->assertStatus(422);

        $this->assertSame(0, GestionIaTask::query()->count());
        $this->assertSame(0, AuditEntry::query()->where('event', 'tasks_published')->count());
    }

    // ---- Upsert -------------------------------------------------------------------------------------------------------

    public function test_new_tasks_are_created_as_sent(): void
    {
        $this->publish([
            $this->task('ejemplo-alias'),
            $this->task('ejemplo-token', ['status' => 'done', 'level' => 2, 'minutes' => 15]),
        ])->assertOk()->assertExactJson(['created' => 2, 'updated' => 0, 'done' => 0, 'unchanged' => 0]);

        $alias = GestionIaTask::query()->where('external_id', 'ejemplo-alias')->firstOrFail();
        $this->assertSame('pending', $alias->status);
        $this->assertSame('ejemplo', $alias->office);
        $this->assertSame(["Abrir una terminal\n  y escribir el comando de ejemplo", 'Copiar el alias en el chat'], $alias->steps);
        $this->assertNull($alias->done_by);
        $this->assertNull($alias->done_at);

        $token = GestionIaTask::query()->where('external_id', 'ejemplo-token')->firstOrFail();
        $this->assertSame('done', $token->status);
        $this->assertSame('hub', $token->done_by);
        $this->assertNotNull($token->done_at);
    }

    public function test_a_pending_task_takes_the_new_texts(): void
    {
        $this->publish([$this->task('ejemplo-alias')])->assertOk();

        $this->publish([$this->task('ejemplo-alias', ['title' => 'Título nuevo', 'steps' => ['Un solo paso'], 'why' => null, 'level' => 2])])
            ->assertOk()->assertExactJson(['created' => 0, 'updated' => 1, 'done' => 0, 'unchanged' => 0]);

        $task = GestionIaTask::query()->where('external_id', 'ejemplo-alias')->firstOrFail();
        $this->assertSame('Título nuevo', $task->title);
        $this->assertSame(['Un solo paso'], $task->steps);
        $this->assertNull($task->why);
        $this->assertSame(2, $task->level);
        $this->assertSame('pending', $task->status);
    }

    public function test_the_hub_closes_a_pending_task(): void
    {
        $this->publish([$this->task('ejemplo-alias')])->assertOk();

        $this->publish([$this->task('ejemplo-alias', ['status' => 'done'])])
            ->assertOk()->assertExactJson(['created' => 0, 'updated' => 0, 'done' => 1, 'unchanged' => 0]);

        $task = GestionIaTask::query()->where('external_id', 'ejemplo-alias')->firstOrFail();
        $this->assertSame('done', $task->status);
        $this->assertSame('hub', $task->done_by);
        $this->assertNotNull($task->done_at);
        $this->api('GET', '/tasks/marks')->assertOk()->assertExactJson(['marks' => []]);
    }

    public function test_a_done_task_stays_done_and_untouched(): void
    {
        $byTracker = GestionIaTask::factory()->done(GestionIaTask::DONE_BY_TRACKER)->create(['external_id' => 'ejemplo-alias', 'title' => 'Original']);
        $byHub = GestionIaTask::factory()->done(GestionIaTask::DONE_BY_HUB)->create(['external_id' => 'ejemplo-token', 'title' => 'Original']);
        $before = [$byTracker->fresh()->toArray(), $byHub->fresh()->toArray()];
        $this->travel(5)->minutes();

        $this->publish([
            $this->task('ejemplo-alias', ['title' => 'Cambiado', 'status' => 'pending']),
            $this->task('ejemplo-token', ['title' => 'Cambiado', 'status' => 'done']),
        ])->assertOk()->assertExactJson(['created' => 0, 'updated' => 0, 'done' => 0, 'unchanged' => 2]);

        $this->assertSame($before, [$byTracker->fresh()->toArray(), $byHub->fresh()->toArray()]);
        // The Tracker's «Hecho» is still waiting for the hub.
        $this->api('GET', '/tasks/marks')->assertOk()->assertJsonPath('marks.0.id', 'ejemplo-alias')->assertJsonCount(1, 'marks');
    }

    public function test_the_same_body_twice_changes_nothing_the_second_time(): void
    {
        $body = [$this->task('ejemplo-alias'), $this->task('ejemplo-token', ['status' => 'done']), $this->task('ejemplo-nulo', ['unblocks' => null, 'why' => null])];
        $this->publish($body)->assertOk()->assertJsonPath('created', 3);
        $before = GestionIaTask::query()->orderBy('id')->get()->toArray();
        $audits = AuditEntry::query()->count();
        $this->travel(5)->minutes();

        $this->publish($body)->assertOk()->assertExactJson(['created' => 0, 'updated' => 0, 'done' => 0, 'unchanged' => 3]);

        $this->assertSame($before, GestionIaTask::query()->orderBy('id')->get()->toArray());
        $this->assertSame($audits, AuditEntry::query()->count());
    }

    public function test_a_task_the_hub_stops_sending_stays(): void
    {
        $this->publish([$this->task('ejemplo-alias'), $this->task('ejemplo-token')])->assertOk();

        $this->publish([$this->task('ejemplo-token')])->assertOk()->assertJsonPath('unchanged', 1);
        $this->publish([])->assertOk()->assertExactJson(['created' => 0, 'updated' => 0, 'done' => 0, 'unchanged' => 0]);

        $this->assertSame(['ejemplo-alias', 'ejemplo-token'], GestionIaTask::query()->pending()->orderBy('external_id')->pluck('external_id')->all());
    }

    public function test_the_upsert_is_audited_with_counts_only(): void
    {
        $this->publish([$this->task('ejemplo-alias', ['title' => 'Título privado de ejemplo'])])->assertOk();

        $entry = AuditEntry::query()->where('event', 'tasks_published')->sole();
        $this->assertSame('api', $entry->channel);
        $this->assertSame('Gestión IA (puente)', $entry->actor_label);
        $this->assertNull($entry->app_id);
        $this->assertSame(['created' => 1, 'updated' => 0, 'done' => 0, 'unchanged' => 0], $entry->new_values);
        $this->assertStringNotContainsString('privado', json_encode([$entry->old_values, $entry->new_values]));
    }

    // ---- The «Hecho» flow ---------------------------------------------------------------------------------------------

    public function test_the_owner_marks_reach_the_hub_and_leave_once_taken(): void
    {
        $this->publish([$this->task('ejemplo-alias'), $this->task('ejemplo-token'), $this->task('ejemplo-otra')])->assertOk();
        $this->api('GET', '/tasks/marks')->assertOk()->assertExactJson(['marks' => []]);

        $owner = User::factory()->admin()->create();
        Setting::query()->updateOrCreate(['key' => Settings::GESTION_IA_OWNER], ['value' => (string) $owner->id]);
        $this->signIn($owner, Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']));

        $token = GestionIaTask::query()->where('external_id', 'ejemplo-token')->firstOrFail();
        $alias = GestionIaTask::query()->where('external_id', 'ejemplo-alias')->firstOrFail();
        $this->put(route('gestion-ia.tasks.done', $token->id))->assertRedirect();
        $this->travel(1)->minutes();
        $this->put(route('gestion-ia.tasks.done', $alias->id))->assertRedirect();

        $marks = $this->api('GET', '/tasks/marks')->assertOk();
        $this->assertSame(['ejemplo-token', 'ejemplo-alias'], array_column($marks->json('marks'), 'id'));
        $this->assertSame(['id', 'done_at'], array_keys($marks->json('marks.0')));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $marks->json('marks.0.done_at'));

        $this->api('POST', '/tasks/marks/taken', ['ids' => ['ejemplo-token', 'ejemplo-otra', 'ejemplo-desconocida']])
            ->assertOk()->assertExactJson(['taken' => 1]);
        $this->assertSame(['ejemplo-alias'], array_column($this->api('GET', '/tasks/marks')->json('marks'), 'id'));
        $this->assertNotNull($token->fresh()->taken_at);
        $this->assertNull(GestionIaTask::query()->where('external_id', 'ejemplo-otra')->value('taken_at'));

        $this->api('POST', '/tasks/marks/taken', ['ids' => ['ejemplo-token', 'ejemplo-alias']])->assertOk()->assertExactJson(['taken' => 1]);
        $this->api('POST', '/tasks/marks/taken', ['ids' => ['ejemplo-token', 'ejemplo-alias']])->assertOk()->assertExactJson(['taken' => 0]);
        $this->api('GET', '/tasks/marks')->assertOk()->assertExactJson(['marks' => []]);

        // A taken mark is still a Tracker «Hecho»: the hub sending it again as pending or done leaves it alone.
        $this->publish([$this->task('ejemplo-token')])->assertOk()->assertJsonPath('unchanged', 1);
        $this->assertSame('tracker', $token->fresh()->done_by);
    }

    public function test_a_hub_close_is_not_a_mark(): void
    {
        GestionIaTask::factory()->done(GestionIaTask::DONE_BY_HUB)->create(['external_id' => 'ejemplo-token']);

        $this->api('GET', '/tasks/marks')->assertOk()->assertExactJson(['marks' => []]);
        $this->api('POST', '/tasks/marks/taken', ['ids' => ['ejemplo-token']])->assertOk()->assertExactJson(['taken' => 0]);
        $this->assertNull(GestionIaTask::query()->where('external_id', 'ejemplo-token')->value('taken_at'));
    }

    public function test_the_taken_confirmation_has_limits_and_is_audited_with_its_count(): void
    {
        GestionIaTask::factory()->done(GestionIaTask::DONE_BY_TRACKER)->create(['external_id' => 'ejemplo-alias', 'title' => 'Título privado de ejemplo']);

        $this->api('POST', '/tasks/marks/taken', [])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->api('POST', '/tasks/marks/taken', ['ids' => 'ejemplo-alias'])->assertStatus(422);
        $this->api('POST', '/tasks/marks/taken', ['ids' => ['Ejemplo Alias']])->assertStatus(422);
        $this->api('POST', '/tasks/marks/taken', ['ids' => array_map(fn (int $i) => 'ejemplo-'.$i, range(1, 201))])->assertStatus(422);
        $this->api('POST', '/tasks/marks/taken', ['ids' => array_map(fn (int $i) => 'ejemplo-'.$i, range(1, 200))])->assertOk()->assertExactJson(['taken' => 0]);
        $this->assertSame(0, AuditEntry::query()->where('event', 'task_marks_taken')->count());

        $this->api('POST', '/tasks/marks/taken', ['ids' => ['ejemplo-alias']])->assertOk()->assertExactJson(['taken' => 1]);

        $entry = AuditEntry::query()->where('event', 'task_marks_taken')->sole();
        $this->assertSame('api', $entry->channel);
        $this->assertSame('Gestión IA (puente)', $entry->actor_label);
        $this->assertSame(['taken' => 1], $entry->new_values);
        $this->assertStringNotContainsString('privado', json_encode([$entry->old_values, $entry->new_values]));
    }

    // ---- What goes out and what is shown ------------------------------------------------------------------------------

    public function test_responses_carry_counts_ids_and_times_only(): void
    {
        GestionIaTask::factory()->done(GestionIaTask::DONE_BY_TRACKER)->create(['external_id' => 'ejemplo-alias', 'title' => 'Título privado', 'office' => 'oficina-privada']);

        $bodies = [
            (string) $this->publish([$this->task('ejemplo-token', ['title' => 'Otro título privado'])])->getContent(),
            (string) $this->api('GET', '/tasks/marks')->getContent(),
            (string) $this->api('POST', '/tasks/marks/taken', ['ids' => ['ejemplo-alias']])->getContent(),
        ];

        foreach ($bodies as $body) {
            foreach (['privad', 'ejemplo-token', 'office', 'title', 'steps', 'why', 'Abrir'] as $private) {
                $this->assertStringNotContainsString($private, $body, $private);
            }
        }
    }

    public function test_a_script_title_is_stored_as_given_and_shown_escaped(): void
    {
        $title = '<script>alert("ejemplo")</script>';
        $step = '<img src=x onerror="alert(1)">';
        $this->publish([$this->task('ejemplo-alias', ['title' => $title, 'steps' => [$step]])])->assertOk();
        $this->assertSame($title, GestionIaTask::query()->where('external_id', 'ejemplo-alias')->value('title'));

        $owner = User::factory()->admin()->create();
        Setting::query()->updateOrCreate(['key' => Settings::GESTION_IA_OWNER], ['value' => (string) $owner->id]);
        $this->signIn($owner, Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']));

        $page = $this->get(route('gestion-ia.tasks.index'))->assertOk();
        $page->assertDontSee($title, false)->assertDontSee($step, false);
        $page->assertSee(e($title), false)->assertSee(e($step), false);
    }

    // ---- A database failure -------------------------------------------------------------------------------------------

    /** Everything logged from now on, as one line per record (level, message and context). */
    private function logged(): \ArrayObject
    {
        $records = new \ArrayObject;
        Event::listen(MessageLogged::class, function (MessageLogged $event) use ($records): void {
            $records[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });

        return $records;
    }

    /** The insert of a new task fails with a database error whose bindings carry the task's texts. */
    private function failInserts(\Throwable $error): void
    {
        GestionIaTask::creating(fn () => throw $error);
    }

    private function queryErrorWithTexts(string $sqlState, int $driverCode, string $message): QueryException
    {
        return new QueryException('mysql', 'insert into `gestion_ia_tasks` (`title`, `steps`, `why`) values (?, ?, ?)',
            ['TITULO-DISTINTIVO', '["PASO-DISTINTIVO"]', 'MOTIVO-DISTINTIVO'], $this->pdoError($sqlState, $driverCode, $message));
    }

    public function test_a_database_error_answers_in_the_api_shape_and_keeps_the_texts_out_of_the_log(): void
    {
        $logs = $this->logged();
        $this->failInserts($this->queryErrorWithTexts('42S22', 1054, "Unknown column 'PASO-DISTINTIVO'"));

        $response = $this->publish([$this->task('ejemplo-alias', ['title' => 'TITULO-DISTINTIVO', 'steps' => ['PASO-DISTINTIVO'], 'why' => 'MOTIVO-DISTINTIVO'])]);

        $response->assertStatus(500)->assertExactJson(['error' => ['code' => 'server_error', 'message' => 'The tasks could not be saved. Nothing changed; send the list again later.']]);
        $this->assertSame(0, GestionIaTask::query()->count());
        $this->assertNotEmpty($logs->getArrayCopy());
        $all = implode("\n", $logs->getArrayCopy());
        $this->assertStringContainsString('QueryException', $all);
        foreach (['DISTINTIVO', 'gestion_ia_tasks', 'Unknown column'] as $private) {
            $this->assertStringNotContainsString($private, $all, $private);
        }
    }

    public function test_a_deadlock_that_persists_is_a_conflict_and_keeps_the_texts_out_of_the_log(): void
    {
        $logs = $this->logged();
        $this->failInserts($this->queryErrorWithTexts('40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'));

        $this->publish([$this->task('ejemplo-alias', ['steps' => ['PASO-DISTINTIVO']])])
            ->assertStatus(409)
            ->assertExactJson(['error' => ['code' => 'conflict', 'message' => 'Another change to these tasks was saved at the same time. Nothing changed; send the list again.']]);

        $this->assertSame(0, GestionIaTask::query()->count());
        $this->assertStringNotContainsString('DISTINTIVO', implode("\n", $logs->getArrayCopy()));
    }

    public function test_a_database_error_while_taking_marks_answers_in_the_api_shape(): void
    {
        $logs = $this->logged();
        GestionIaTask::factory()->done(GestionIaTask::DONE_BY_TRACKER)->create(['external_id' => 'ejemplo-alias']);
        // take() is a mass update (no model events): make the query itself fail by renaming the column it writes.
        Schema::table('gestion_ia_tasks', fn (Blueprint $table) => $table->renameColumn('taken_at', 'taken_at_old'));

        $this->api('POST', '/tasks/marks/taken', ['ids' => ['ejemplo-alias']])
            ->assertStatus(500)->assertJsonPath('error.code', 'server_error');

        $all = implode("\n", $logs->getArrayCopy());
        $this->assertStringContainsString('QueryException', $all);
        $this->assertStringNotContainsString('ejemplo-alias', $all);
    }
}
