<?php

namespace Tests\Feature\GestionIa;

use App\Http\Middleware\LimitRequestBody;
use App\Models\AuditEntry;
use App\Models\GestionIaMilestone;
use App\Models\GestionIaProject;
use App\Models\GestionIaTask;
use App\Models\GestionIaToken;
use App\Models\TrackedApp;
use App\Support\GestionIa\ProjectBoard;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsDatabaseErrors;
use Tests\TestCase;

/**
 * G6a (contract 1.4): the hub publishes every office's progress (milestones and their steps) through the bridge in one
 * bulk call. Bridge scope, HTTPS and limits as in 1.3; validation and its limits; the `blocked_by` rule; idempotency;
 * the archive of missing milestones and offices; the `apps` mapping; the `pendiente` link to the owner's tasks.
 * Invented offices, apps and texts only.
 */
class GestionIaBridgeProjectsApiTest extends TestCase
{
    use BuildsDatabaseErrors;
    use RefreshDatabase;

    private const BASE = 'https://tracker.example.test/api/v1/gestion-ia/bridge';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['gestion_ia.require_https' => true]);

        [$this->token] = GestionIaToken::issueBridge('Puente del centro');
    }

    /** @param array<string, mixed> $data */
    private function api(string $method, string $path, array $data = [], ?string $token = null, bool $https = true): TestResponse
    {
        $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.($token ?? $this->token)];
        $url = ($https ? self::BASE : str_replace('https://', 'http://', self::BASE)).$path;

        return $this->withHeaders($headers)->json($method, $url, $data, $https ? ['HTTPS' => 'on'] : []);
    }

    /**
     * An invented step as the hub sends it.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function step(string $title = 'Crear la cuenta de ejemplo', array $extra = []): array
    {
        return $extra + ['title' => $title, 'owner' => 'user', 'status' => 'pending'];
    }

    /**
     * An invented milestone as the hub sends it: in progress, with two steps.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function milestone(string $id, array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'title' => 'Alertas de ejemplo',
            'status' => 'in_progress',
            'progress' => 40,
            'target' => '2026-12-20',
            'steps' => [
                $this->step('Crear la app de ejemplo', ['status' => 'done']),
                $this->step('Esperar la aprobación del proveedor de ejemplo', ['owner' => 'external']),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function blocked(array $extra = []): array
    {
        return $extra + [
            'kind' => 'external',
            'who' => 'Proveedor de ejemplo',
            'reason' => 'El proveedor de ejemplo debe aprobar la cuenta',
            'since' => '2026-11-28',
        ];
    }

    /**
     * An invented office as the hub sends it.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function office(string $office, array $extra = []): array
    {
        return $extra + [
            'office' => $office,
            'name' => 'Oficina de ejemplo',
            'apps' => [],
            'summary' => 'Una línea de ejemplo sobre el avance',
            'updated' => '2026-12-02',
            'milestones' => [$this->milestone('meta-ejemplo')],
        ];
    }

    /** @param list<array<string, mixed>> $offices */
    private function publish(array $offices): TestResponse
    {
        return $this->api('PUT', '/projects', ['offices' => $offices]);
    }

    /** @return array<string, int> */
    private function counts(int $created = 0, int $updated = 0, int $unchanged = 0, int $archived = 0, int $restored = 0): array
    {
        return compact('created', 'updated', 'unchanged', 'archived', 'restored');
    }

    // ---- Authentication -----------------------------------------------------------------------------------------------

    public function test_only_the_bridge_token_reaches_the_projects_route(): void
    {
        [$project] = GestionIaToken::issueForApp(TrackedApp::factory()->create(['code' => 'APP-61']), 'Coordinador');
        $body = ['offices' => [$this->office('ejemplo')]];

        $this->withHeaders(['Accept' => 'application/json'])->json('PUT', self::BASE.'/projects', $body, ['HTTPS' => 'on'])
            ->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        $this->api('PUT', '/projects', $body, 'trk_gia_'.str_repeat('B', 64))->assertStatus(401);
        $this->api('PUT', '/projects', $body, $project)->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');

        $this->assertSame(0, GestionIaProject::query()->count());
    }

    public function test_a_revoked_bridge_token_is_refused(): void
    {
        GestionIaToken::query()->where('scope', GestionIaToken::SCOPE_BRIDGE)->update(['revoked_at' => now()]);

        $this->publish([$this->office('ejemplo')])->assertStatus(401);
        $this->assertSame(0, GestionIaProject::query()->count());
    }

    public function test_plain_http_is_refused_before_the_token_is_read(): void
    {
        $this->api('PUT', '/projects', ['offices' => [$this->office('ejemplo')]], null, false)
            ->assertStatus(403)->assertJsonPath('error.code', 'https_required');
        $this->assertSame(0, GestionIaProject::query()->count());
    }

    public function test_the_token_is_limited_to_60_requests_a_minute(): void
    {
        $id = GestionIaToken::query()->where('scope', 'bridge')->value('id');
        RateLimiter::clear('gestion-ia-token:'.$id);
        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit('gestion-ia-token:'.$id, 60);
        }

        $this->publish([$this->office('ejemplo')])->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
        $this->assertSame(0, GestionIaProject::query()->count());
    }

    // ---- Limits -------------------------------------------------------------------------------------------------------

    public function test_at_most_40_offices_of_20_milestones_of_15_steps(): void
    {
        $offices = fn (int $n) => array_map(fn (int $i) => $this->office('oficina-'.$i, ['milestones' => []]), range(1, $n));
        $milestones = fn (int $n) => array_map(fn (int $i) => $this->milestone('meta-'.$i, ['steps' => []]), range(1, $n));
        $steps = fn (int $n) => array_map(fn (int $i) => $this->step('Paso de ejemplo '.$i), range(1, $n));

        $this->publish($offices(41))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->publish([$this->office('ejemplo', ['milestones' => $milestones(21)])])->assertStatus(422);
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['steps' => $steps(16)])]])])->assertStatus(422);
        $this->publish([$this->office('ejemplo', ['apps' => array_map(fn (int $i) => 'APP-'.$i, range(1, 11))])])->assertStatus(422);
        $this->assertSame(0, GestionIaProject::query()->count());

        $this->publish($offices(40))->assertOk()->assertJsonPath('offices.created', 40);
        $this->publish([$this->office('ejemplo', [
            'apps' => array_map(fn (int $i) => 'APP-'.$i, range(1, 10)),
            'milestones' => array_map(fn (int $i) => $this->milestone('meta-'.$i, ['steps' => $steps(15)]), range(1, 20)),
        ])])->assertOk()->assertJsonPath('milestones.created', 20);
    }

    public function test_every_field_is_checked_at_its_edge(): void
    {
        $refusedOffice = [
            ['office' => 'Ejemplo Uno'], ['office' => '-ejemplo'], ['office' => str_repeat('o', 41)], ['office' => '../ejemplo'],
            ['name' => ''], ['name' => str_repeat('n', 81)],
            ['summary' => ''], ['summary' => str_repeat('s', 301)],
            ['updated' => '02/12/2026'], ['updated' => '2026-13-01'], ['updated' => null],
            ['apps' => 'APP-17'], ['apps' => ['app 17']], ['apps' => [str_repeat('A', 21)]],
            ['milestones' => 'una meta'],
            ['otro' => 'campo desconocido'],
        ];
        $refusedMilestone = [
            ['id' => 'Meta_Uno'], ['id' => '-meta'], ['id' => str_repeat('m', 61)],
            ['title' => ''], ['title' => str_repeat('t', 201)],
            ['status' => 'cerrada'],
            ['progress' => -1], ['progress' => 101], ['progress' => 'mitad'], ['progress' => 40.5],
            ['target' => '20-12-2026'],
            ['steps' => 'un paso'],
            ['otro' => 'campo desconocido'],
        ];
        $refusedStep = [
            ['title' => ''], ['title' => str_repeat('p', 201)],
            ['owner' => 'El Usuario'], ['owner' => ''],
            ['status' => 'blocked'],
            ['pendiente' => 'Tarea_Uno'], ['pendiente' => str_repeat('i', 101)],
            ['otro' => 'campo desconocido'],
        ];

        foreach ($refusedOffice as $change) {
            $this->publish([$this->office('ejemplo', $change)])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
        foreach ($refusedMilestone as $change) {
            $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', $change)]])])->assertStatus(422);
        }
        foreach ($refusedStep as $change) {
            $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['steps' => [$this->step('Paso', $change)]])]])])
                ->assertStatus(422);
        }
        $this->api('PUT', '/projects', [])->assertStatus(422);
        $this->api('PUT', '/projects', ['offices' => 'todas'])->assertStatus(422);
        $this->assertSame(0, GestionIaProject::query()->count());

        $this->publish([
            $this->office(str_repeat('o', 40), ['name' => str_repeat('n', 80), 'summary' => str_repeat('s', 300), 'apps' => ['APP-17'], 'milestones' => [
                $this->milestone(str_repeat('m', 60), ['title' => str_repeat('t', 200), 'progress' => 0, 'target' => null, 'steps' => [
                    $this->step(str_repeat('p', 200), ['owner' => 'coordinator', 'status' => 'in_progress', 'pendiente' => str_repeat('i', 100)]),
                    $this->step('Paso de otra oficina', ['owner' => 'centro.sub_1-a']),
                    $this->step('Paso sin pendiente', ['pendiente' => null]),
                ]]),
                $this->milestone('meta-sin-fecha', ['status' => 'planned', 'progress' => 0]),
            ]]),
            $this->office('0-ejemplo', ['name' => 'n', 'summary' => 's', 'milestones' => []]),
        ])->assertOk()->assertJsonPath('offices.created', 2)->assertJsonPath('milestones.created', 2);
    }

    public function test_progress_100_only_with_done(): void
    {
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['progress' => 100])]])])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['offices.0.milestones.0.progress']]]);
        $this->assertSame(0, GestionIaProject::query()->count());

        $this->publish([$this->office('ejemplo', ['milestones' => [
            $this->milestone('meta-hecha', ['status' => 'done', 'progress' => 100]),
            $this->milestone('meta-hecha-estimada', ['status' => 'done', 'progress' => 90]),
        ]])])->assertOk()->assertJsonPath('milestones.created', 2);
    }

    public function test_blocked_by_is_required_with_blocked_and_refused_otherwise(): void
    {
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['status' => 'blocked'])]])])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['offices.0.milestones.0.blocked_by']]]);

        foreach (['planned', 'in_progress', 'done'] as $status) {
            $this->publish([$this->office('ejemplo', ['milestones' => [
                $this->milestone('meta', ['status' => $status, 'progress' => $status === 'done' ? 100 : 10, 'blocked_by' => $this->blocked()]),
            ]])])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['offices.0.milestones.0.blocked_by']]]);
        }

        $refused = [
            ['kind' => 'tercero'], ['kind' => null],
            ['who' => ''], ['who' => str_repeat('w', 81)],
            ['reason' => ''], ['reason' => str_repeat('r', 301)],
            ['since' => ''], ['since' => '28/11/2026'],
            ['otro' => 'campo desconocido'],
        ];
        foreach ($refused as $change) {
            $this->publish([$this->office('ejemplo', ['milestones' => [
                $this->milestone('meta', ['status' => 'blocked', 'blocked_by' => $this->blocked($change)]),
            ]])])->assertStatus(422);
        }
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['status' => 'blocked', 'blocked_by' => 'Proveedor'])]])])
            ->assertStatus(422);
        $this->assertSame(0, GestionIaProject::query()->count());

        $this->publish([$this->office('ejemplo', ['milestones' => array_map(
            fn (string $kind) => $this->milestone('meta-'.$kind, ['status' => 'blocked', 'blocked_by' => $this->blocked([
                'kind' => $kind, 'who' => str_repeat('w', 80), 'reason' => str_repeat('r', 300),
            ])]),
            ['external', 'user', 'office', 'decision'],
        )])])->assertOk()->assertJsonPath('milestones.created', 4);

        $meta = GestionIaMilestone::query()->where('external_id', 'meta-external')->sole();
        $this->assertSame(['external', str_repeat('w', 80), str_repeat('r', 300), '2026-11-28'], [
            $meta->blocked_kind, $meta->blocked_who, $meta->blocked_reason, $meta->blocked_since?->toDateString(),
        ]);
    }

    public function test_one_body_cannot_repeat_an_office_or_a_milestone_of_one_office(): void
    {
        $this->publish([$this->office('ejemplo'), $this->office('ejemplo', ['name' => 'Otra'])])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['offices.1.office']]]);
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta'), $this->milestone('meta', ['title' => 'Otra'])]])])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['offices.0.milestones.1.id']]]);
        $this->assertSame(0, GestionIaProject::query()->count());

        // The same milestone id in two offices is two milestones.
        $this->publish([$this->office('ejemplo'), $this->office('otra-oficina')])
            ->assertOk()->assertJsonPath('offices.created', 2)->assertJsonPath('milestones.created', 2);
    }

    public function test_a_body_over_one_mebibyte_is_refused_before_it_is_read(): void
    {
        $json = (string) json_encode(['offices' => [$this->office('ejemplo')]]);
        $raw = fn (string $body, array $server = []) => $this->call('PUT', self::BASE.'/projects', [], [], [], $server + [
            'HTTPS' => 'on',
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ], $body);

        $raw($json.str_repeat(' ', 1_048_577 - strlen($json)), ['CONTENT_LENGTH' => '1048577'])
            ->assertStatus(413)->assertJsonPath('error.code', 'payload_too_large');
        $raw($json.str_repeat(' ', 1_048_577 - strlen($json)))->assertStatus(413);
        $this->assertSame(0, GestionIaProject::query()->count());

        $raw($json.str_repeat(' ', 1_048_576 - strlen($json)), ['CONTENT_LENGTH' => '1048576'])->assertOk()->assertJsonPath('offices.created', 1);
    }

    public function test_a_realistic_board_fits_in_the_body_limit(): void
    {
        // 20 offices of 8 milestones of 6 ordinary steps: more than the hub really sends.
        $offices = array_map(fn (int $o) => $this->office('oficina-'.$o, [
            'apps' => ['APP-'.$o],
            'milestones' => array_map(fn (int $m) => $this->milestone('meta-'.$m, [
                'steps' => array_map(fn (int $s) => $this->step('Paso de ejemplo número '.$s.' de la meta', ['pendiente' => "oficina-{$o}-tarea-{$m}-{$s}"]), range(1, 6)),
            ]), range(1, 8)),
        ]), range(1, 20));

        $this->assertLessThan(LimitRequestBody::DEFAULT_BYTES, strlen((string) json_encode(['offices' => $offices])));
        $this->publish($offices)->assertOk()->assertJsonPath('offices.created', 20)->assertJsonPath('milestones.created', 160);
    }

    public function test_a_refused_body_changes_nothing_at_all(): void
    {
        $this->publish([$this->office('ejemplo')])->assertOk();
        $before = [GestionIaProject::query()->get()->toArray(), GestionIaMilestone::query()->get()->toArray()];

        $this->publish([$this->office('otra'), $this->office('mala', ['milestones' => [$this->milestone('meta', ['progress' => 300])]])])
            ->assertStatus(422);

        $this->assertSame($before, [GestionIaProject::query()->get()->toArray(), GestionIaMilestone::query()->get()->toArray()]);
        $this->assertSame(1, AuditEntry::query()->where('event', 'projects_published')->count());
    }

    // ---- Upsert and idempotency ---------------------------------------------------------------------------------------

    public function test_offices_and_milestones_are_stored_as_sent_in_order(): void
    {
        $this->publish([$this->office('panel-ejemplo', [
            'name' => 'Panel de ejemplo',
            'apps' => ['APP-17', 'APP-18'],
            'milestones' => [
                $this->milestone('segunda', ['title' => 'Primera en la lista']),
                $this->milestone('alertas', [
                    'status' => 'blocked', 'progress' => 30, 'target' => null, 'blocked_by' => $this->blocked(),
                    'steps' => [
                        $this->step('Crear la app de ejemplo', ['status' => 'done']),
                        $this->step('Verificar el negocio de ejemplo', ['pendiente' => 'panel-ejemplo-verificar']),
                        $this->step('Esperar al proveedor de ejemplo', ['owner' => 'external']),
                    ],
                ]),
            ],
        ])])->assertOk()->assertExactJson([
            'offices' => $this->counts(created: 1),
            'milestones' => $this->counts(created: 2),
            'unknown_apps' => ['APP-17', 'APP-18'],
        ]);

        $project = GestionIaProject::query()->where('office', 'panel-ejemplo')->sole();
        $this->assertSame(['Panel de ejemplo', ['APP-17', 'APP-18'], 'Una línea de ejemplo sobre el avance', '2026-12-02', null], [
            $project->name, $project->apps, $project->summary, $project->updated_on?->toDateString(), $project->archived_at,
        ]);

        $milestones = $project->milestones()->get();
        $this->assertSame(['segunda', 'alertas'], $milestones->pluck('external_id')->all());
        $alertas = $milestones->last();
        $this->assertSame(['Alertas de ejemplo', 'blocked', 30, null, 1], [
            $alertas->title, $alertas->status, $alertas->progress, $alertas->target, $alertas->position,
        ]);
        $this->assertSame([
            ['title' => 'Crear la app de ejemplo', 'owner' => 'user', 'status' => 'done', 'pendiente' => null],
            ['title' => 'Verificar el negocio de ejemplo', 'owner' => 'user', 'status' => 'pending', 'pendiente' => 'panel-ejemplo-verificar'],
            ['title' => 'Esperar al proveedor de ejemplo', 'owner' => 'external', 'status' => 'pending', 'pendiente' => null],
        ], $alertas->steps);
        $this->assertSame('2026-12-20', $milestones->first()->target?->toDateString());
        $this->assertNull($milestones->first()->blocked_kind);
    }

    public function test_the_same_body_twice_changes_nothing_the_second_time(): void
    {
        $body = [
            $this->office('ejemplo', ['apps' => ['APP-17'], 'milestones' => [
                $this->milestone('meta-uno'),
                $this->milestone('meta-dos', ['status' => 'blocked', 'blocked_by' => $this->blocked(), 'target' => null]),
            ]]),
            $this->office('otra', ['milestones' => []]),
        ];
        TrackedApp::factory()->create(['code' => 'APP-17']);
        $this->publish($body)->assertOk();
        $this->travel(5)->minutes();
        $before = [GestionIaProject::query()->get()->toArray(), GestionIaMilestone::query()->get()->toArray()];
        $audits = AuditEntry::query()->count();

        $this->publish($body)->assertOk()->assertExactJson([
            'offices' => $this->counts(unchanged: 2),
            'milestones' => $this->counts(unchanged: 2),
            'unknown_apps' => [],
        ]);

        $this->assertSame($before, [GestionIaProject::query()->get()->toArray(), GestionIaMilestone::query()->get()->toArray()]);
        $this->assertSame($audits, AuditEntry::query()->count());
    }

    public function test_a_changed_field_updates_only_that_office_or_milestone(): void
    {
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('uno'), $this->milestone('dos')]]), $this->office('otra')])->assertOk();

        $this->publish([
            $this->office('ejemplo', ['summary' => 'Otra línea', 'milestones' => [
                $this->milestone('uno', ['progress' => 55]),
                $this->milestone('dos'),
            ]]),
            $this->office('otra', ['milestones' => [$this->milestone('meta-ejemplo', ['steps' => [$this->step('Un paso nuevo')]])]]),
        ])->assertOk()->assertExactJson([
            'offices' => $this->counts(updated: 1, unchanged: 1),
            'milestones' => $this->counts(updated: 2, unchanged: 1),
            'unknown_apps' => [],
        ]);

        $this->assertSame('Otra línea', GestionIaProject::query()->where('office', 'ejemplo')->value('summary'));
        $this->assertSame(55, GestionIaMilestone::query()->where('external_id', 'uno')->sole()->progress);
    }

    public function test_a_reordered_milestone_list_keeps_the_rows_and_takes_the_order(): void
    {
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('uno'), $this->milestone('dos')]])])->assertOk();
        $ids = GestionIaMilestone::query()->orderBy('external_id')->pluck('id', 'external_id')->all();

        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('dos'), $this->milestone('uno')]])])
            ->assertOk()->assertJsonPath('milestones.updated', 2);

        $this->assertSame($ids, GestionIaMilestone::query()->orderBy('external_id')->pluck('id', 'external_id')->all());
        $this->assertSame(['dos', 'uno'], GestionIaProject::query()->sole()->milestones()->pluck('external_id')->all());
    }

    public function test_unblocking_a_milestone_clears_its_blocker(): void
    {
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['status' => 'blocked', 'blocked_by' => $this->blocked()])]])])->assertOk();

        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta')]])])->assertOk()->assertJsonPath('milestones.updated', 1);

        $meta = GestionIaMilestone::query()->sole();
        $this->assertSame(['in_progress', null, null, null, null], [$meta->status, $meta->blocked_kind, $meta->blocked_who, $meta->blocked_reason, $meta->blocked_since]);
    }

    // ---- Archive ------------------------------------------------------------------------------------------------------

    public function test_a_milestone_the_hub_stops_sending_is_archived_and_comes_back_when_sent_again(): void
    {
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('uno'), $this->milestone('dos')]])])->assertOk();

        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('uno')]])])->assertOk()->assertExactJson([
            'offices' => $this->counts(unchanged: 1),
            'milestones' => $this->counts(unchanged: 1, archived: 1),
            'unknown_apps' => [],
        ]);

        $dos = GestionIaMilestone::query()->where('external_id', 'dos')->sole();
        $this->assertNotNull($dos->archived_at);
        $this->assertSame('Alertas de ejemplo', $dos->title);
        $this->assertSame(['uno'], GestionIaProject::query()->sole()->milestones()->pluck('external_id')->all());
        $this->assertSame(2, GestionIaMilestone::query()->count());

        // Archived once: sending the same list again changes nothing.
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('uno')]])])->assertOk()
            ->assertJsonPath('milestones', $this->counts(unchanged: 1));

        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('uno'), $this->milestone('dos', ['progress' => 70])]])])
            ->assertOk()->assertJsonPath('milestones', $this->counts(unchanged: 1, restored: 1));

        $dos->refresh();
        $this->assertNull($dos->archived_at);
        $this->assertSame(70, $dos->progress);
    }

    public function test_an_office_the_hub_stops_sending_is_archived_with_its_milestones_kept(): void
    {
        $this->publish([$this->office('ejemplo'), $this->office('otra')])->assertOk();

        $this->publish([$this->office('ejemplo')])->assertOk()->assertExactJson([
            'offices' => $this->counts(unchanged: 1, archived: 1),
            'milestones' => $this->counts(unchanged: 1),
            'unknown_apps' => [],
        ]);

        $otra = GestionIaProject::query()->where('office', 'otra')->sole();
        $this->assertNotNull($otra->archived_at);
        $this->assertNull($otra->milestones()->sole()->archived_at);
        $this->assertSame(['ejemplo'], GestionIaProject::query()->active()->pluck('office')->all());

        $this->publish([$this->office('ejemplo'), $this->office('otra')])->assertOk()
            ->assertJsonPath('offices', $this->counts(unchanged: 1, restored: 1));
        $this->assertNull($otra->refresh()->archived_at);
    }

    public function test_an_empty_list_archives_every_office_and_deletes_nothing(): void
    {
        $this->publish([$this->office('ejemplo'), $this->office('otra')])->assertOk();

        $this->publish([])->assertOk()->assertJsonPath('offices', $this->counts(archived: 2))->assertJsonPath('milestones', $this->counts());

        $this->assertSame(2, GestionIaProject::query()->whereNotNull('archived_at')->count());
        $this->assertSame(2, GestionIaMilestone::query()->count());
    }

    // ---- The apps mapping ---------------------------------------------------------------------------------------------

    public function test_known_app_codes_join_the_project_and_unknown_ones_are_ignored(): void
    {
        $cartera = TrackedApp::factory()->create(['code' => 'APP-17']);
        $bodega = TrackedApp::factory()->create(['code' => 'APP-18']);
        TrackedApp::factory()->create(['code' => 'APP-19']);

        $this->publish([
            $this->office('ejemplo', ['apps' => ['APP-17', 'APP-99', 'APP-18']]),
            $this->office('tesoreria-ejemplo', ['apps' => []]),
        ])->assertOk()->assertJsonPath('unknown_apps', ['APP-99']);

        $project = GestionIaProject::query()->where('office', 'ejemplo')->sole();
        $this->assertSame(['APP-17', 'APP-99', 'APP-18'], $project->apps);
        $this->assertSame([$cartera->id, $bodega->id], $project->trackedApps()->pluck('id')->sort()->values()->all());
        $this->assertTrue(GestionIaProject::query()->where('office', 'tesoreria-ejemplo')->sole()->trackedApps()->isEmpty());

        // An app registered later joins without a new publish.
        $later = TrackedApp::factory()->create(['code' => 'APP-99']);
        $this->assertContains($later->id, $project->trackedApps()->pluck('id')->all());
    }

    public function test_app_codes_match_without_regard_to_case_and_repeats(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-17']);

        $this->publish([$this->office('ejemplo', ['apps' => ['app-17', 'APP-17']])])->assertOk()->assertJsonPath('unknown_apps', []);

        $this->assertSame([$app->id], GestionIaProject::query()->sole()->trackedApps()->pluck('id')->all());
    }

    public function test_the_owner_tasks_of_an_office_join_its_project(): void
    {
        GestionIaTask::factory()->create(['external_id' => 'ejemplo-uno', 'office' => 'ejemplo']);
        GestionIaTask::factory()->done()->create(['external_id' => 'ejemplo-dos', 'office' => 'ejemplo']);
        GestionIaTask::factory()->create(['external_id' => 'otra-uno', 'office' => 'otra']);
        $this->publish([$this->office('ejemplo')])->assertOk();

        $this->assertSame(['ejemplo-uno'], GestionIaProject::query()->sole()->pendingTasks()->pluck('external_id')->all());
    }

    // ---- The pendiente link -------------------------------------------------------------------------------------------

    public function test_a_step_linked_to_an_owner_task_is_done_when_the_task_is_done_on_either_side(): void
    {
        $tracker = GestionIaTask::factory()->create(['external_id' => 'ejemplo-tracker', 'office' => 'ejemplo']);
        $hub = GestionIaTask::factory()->create(['external_id' => 'ejemplo-centro', 'office' => 'ejemplo']);
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['steps' => [
            $this->step('Paso con tarea del Tracker', ['pendiente' => 'ejemplo-tracker']),
            $this->step('Paso con tarea del centro', ['pendiente' => 'ejemplo-centro']),
            $this->step('Paso con tarea que aún no llega', ['pendiente' => 'ejemplo-futura']),
            $this->step('Paso hecho en el centro', ['status' => 'done', 'pendiente' => 'ejemplo-centro']),
            $this->step('Paso sin tarea', ['status' => 'in_progress']),
        ]])]])])->assertOk();
        $milestone = GestionIaMilestone::query()->sole();

        $status = fn () => array_column(ProjectBoard::steps($milestone->fresh()), 'status');
        $linked = fn () => array_column(ProjectBoard::steps($milestone->fresh()), 'task_status');
        $this->assertSame(['pending', 'pending', 'pending', 'done', 'in_progress'], $status());
        $this->assertSame(['pending', 'pending', null, 'pending', null], $linked());

        // The owner taps «Hecho» in the Tracker: the step shows done at once, before the hub takes the mark.
        $tracker->markDoneByTracker();
        $this->assertSame(['done', 'pending', 'pending', 'done', 'in_progress'], $status());

        // The hub closes its task through PUT /tasks: the step shows done too, even if progress still says pending.
        $this->api('PUT', '/tasks', ['tasks' => [[
            'id' => 'ejemplo-centro', 'office' => 'ejemplo', 'title' => 'Tarea de ejemplo', 'level' => 1, 'minutes' => 5,
            'unblocks' => null, 'steps' => [], 'why' => null, 'status' => 'done',
        ]]])->assertOk()->assertJsonPath('done', 1);
        $this->assertSame(['done', 'done', 'pending', 'done', 'in_progress'], $status());
        $this->assertSame(['done', 'done', null, 'done', null], $linked());

        // The stored step keeps what the hub sent: the link never rewrites the hub's data.
        $this->assertSame('pending', $milestone->fresh()->steps[0]['status']);
    }

    public function test_the_steps_of_many_milestones_resolve_their_tasks_in_one_query(): void
    {
        GestionIaTask::factory()->done()->create(['external_id' => 'ejemplo-uno', 'office' => 'ejemplo']);
        $this->publish([$this->office('ejemplo', ['milestones' => array_map(
            fn (int $i) => $this->milestone('meta-'.$i, ['steps' => [$this->step('Paso', ['pendiente' => 'ejemplo-uno'])]]),
            range(1, 5),
        )])])->assertOk();
        $milestones = GestionIaMilestone::query()->get();

        DB::enableQueryLog();
        $steps = ProjectBoard::stepsOf($milestones);
        $this->assertCount(1, DB::getQueryLog());

        $this->assertCount(5, $steps);
        foreach ($milestones as $milestone) {
            $this->assertSame('done', $steps[$milestone->id][0]['status']);
        }
    }

    // ---- What goes out, what is audited, what is logged ---------------------------------------------------------------

    public function test_the_response_carries_counts_and_the_hub_own_codes_only(): void
    {
        $body = (string) $this->publish([$this->office('oficina-privada', [
            'name' => 'Nombre privado', 'summary' => 'Resumen privado', 'apps' => ['APP-77'],
            'milestones' => [$this->milestone('meta-privada', ['title' => 'Título privado', 'status' => 'blocked', 'blocked_by' => $this->blocked(['who' => 'Quién privado', 'reason' => 'Motivo privado'])])],
        ])])->assertOk()->getContent();

        foreach (['privad', 'Privad', 'Alertas', 'Crear la app'] as $private) {
            $this->assertStringNotContainsString($private, $body, $private);
        }
        $this->assertStringContainsString('APP-77', $body);
    }

    public function test_the_publish_is_audited_with_counts_only(): void
    {
        $this->publish([$this->office('ejemplo', ['name' => 'Nombre privado de ejemplo'])])->assertOk();

        $entry = AuditEntry::query()->where('event', 'projects_published')->sole();
        $this->assertSame('api', $entry->channel);
        $this->assertSame('Gestión IA (puente)', $entry->actor_label);
        $this->assertNull($entry->app_id);
        $this->assertSame([
            'offices_created' => 1, 'offices_updated' => 0, 'offices_archived' => 0, 'offices_restored' => 0,
            'milestones_created' => 1, 'milestones_updated' => 0, 'milestones_archived' => 0, 'milestones_restored' => 0,
        ], $entry->new_values);
        $this->assertStringNotContainsString('privado', json_encode([$entry->old_values, $entry->new_values]));
    }

    public function test_script_texts_are_stored_as_given(): void
    {
        $title = '<script>alert("ejemplo")</script>';
        $step = '<img src=x onerror="alert(1)">';
        $this->publish([$this->office('ejemplo', ['summary' => $title, 'milestones' => [$this->milestone('meta', [
            'title' => $title, 'status' => 'blocked', 'blocked_by' => $this->blocked(['reason' => $step]), 'steps' => [$this->step($step)],
        ])]])])->assertOk();

        $this->assertSame($title, GestionIaProject::query()->value('summary'));
        $milestone = GestionIaMilestone::query()->sole();
        $this->assertSame([$title, $step, $step], [$milestone->title, $milestone->blocked_reason, $milestone->steps[0]['title']]);
    }

    /** Everything logged from now on, as one line per record (level, message and context). */
    private function logged(): \ArrayObject
    {
        $records = new \ArrayObject;
        Event::listen(MessageLogged::class, function (MessageLogged $event) use ($records): void {
            $records[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });

        return $records;
    }

    private function queryErrorWithTexts(string $sqlState, int $driverCode, string $message): QueryException
    {
        return new QueryException('mysql', 'insert into `gestion_ia_milestones` (`title`, `steps`, `blocked_reason`) values (?, ?, ?)',
            ['TITULO-DISTINTIVO', '[{"title":"PASO-DISTINTIVO"}]', 'MOTIVO-DISTINTIVO'], $this->pdoError($sqlState, $driverCode, $message));
    }

    public function test_a_database_error_answers_in_the_api_shape_and_keeps_the_texts_out_of_the_log(): void
    {
        $logs = $this->logged();
        GestionIaMilestone::creating(fn () => throw $this->queryErrorWithTexts('42S22', 1054, "Unknown column 'PASO-DISTINTIVO'"));

        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['title' => 'TITULO-DISTINTIVO', 'steps' => [$this->step('PASO-DISTINTIVO')]])]])])
            ->assertStatus(500)
            ->assertExactJson(['error' => ['code' => 'server_error', 'message' => 'The projects could not be saved. Nothing changed; send the list again later.']]);

        $this->assertSame(0, GestionIaProject::query()->count());
        $all = implode("\n", $logs->getArrayCopy());
        $this->assertStringContainsString('QueryException', $all);
        foreach (['DISTINTIVO', 'gestion_ia_milestones', 'Unknown column'] as $private) {
            $this->assertStringNotContainsString($private, $all, $private);
        }
    }

    public function test_a_deadlock_that_persists_is_a_conflict_and_keeps_the_texts_out_of_the_log(): void
    {
        $logs = $this->logged();
        GestionIaMilestone::creating(fn () => throw $this->queryErrorWithTexts('40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'));

        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['steps' => [$this->step('PASO-DISTINTIVO')]])]])])
            ->assertStatus(409)
            ->assertExactJson(['error' => ['code' => 'conflict', 'message' => 'Another change to these projects was saved at the same time. Nothing changed; send the list again.']]);

        $this->assertSame(0, GestionIaProject::query()->count());
        $this->assertStringNotContainsString('DISTINTIVO', implode("\n", $logs->getArrayCopy()));
    }

    // ---- Review fixes (security review, round 1) ----------------------------------------------------------------------

    public function test_an_empty_blocked_by_is_refused_with_any_status(): void
    {
        foreach (['planned', 'blocked'] as $status) {
            foreach ([[], new \stdClass] as $empty) {
                $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['status' => $status, 'blocked_by' => $empty])]])])
                    ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['offices.0.milestones.0.blocked_by']]]);
            }
        }
        $this->assertSame(0, GestionIaProject::query()->count());

        // `null` is still fine on a milestone that is not blocked.
        $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['blocked_by' => null])]])])->assertOk();
    }

    public function test_an_oversized_list_is_refused_before_its_items_are_checked(): void
    {
        $offices = array_fill(0, 5000, ['office' => 'a1']);

        $response = $this->publish($offices)->assertStatus(422);
        $this->assertSame(['offices'], array_keys($response->json('error.fields')));

        $nested = [
            [$this->office('ejemplo', ['milestones' => array_fill(0, 500, ['id' => 'm'])])], 'offices.0.milestones',
            [$this->office('ejemplo', ['apps' => array_fill(0, 500, 'APP-1')])], 'offices.0.apps',
            [$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['steps' => array_fill(0, 500, ['title' => 'p'])])]])], 'offices.0.milestones.0.steps',
        ];
        for ($i = 0; $i < count($nested); $i += 2) {
            $response = $this->publish($nested[$i])->assertStatus(422);
            $this->assertSame([$nested[$i + 1]], array_keys($response->json('error.fields')));
        }
    }

    public function test_a_map_where_a_list_belongs_never_echoes_its_keys(): void
    {
        $key = 'CLAVE-DISTINTIVA-'.str_repeat('x', 200);

        foreach ([
            ['offices' => [$key => $this->office('ejemplo')]],
            ['offices' => [$this->office('ejemplo', ['milestones' => [$key => $this->milestone('meta')]])]],
            ['offices' => [$this->office('ejemplo', ['milestones' => [$this->milestone('meta', ['steps' => [$key => $this->step()]])]])]],
        ] as $body) {
            $content = (string) $this->api('PUT', '/projects', $body)->assertStatus(422)->getContent();
            $this->assertStringNotContainsString('DISTINTIVA', $content);
        }
        $this->assertSame(0, GestionIaProject::query()->count());
    }

    public function test_an_unknown_top_level_field_is_refused(): void
    {
        $content = (string) $this->api('PUT', '/projects', ['offices' => [$this->office('ejemplo')], 'otro' => 1])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['body']]])->getContent();
        $this->assertStringNotContainsString('otro', $content);
        $this->assertSame(0, GestionIaProject::query()->count());
    }

    public function test_only_a_json_body_without_query_parameters_is_read(): void
    {
        $body = ['offices' => [$this->office('ejemplo')]];

        $this->api('PUT', '/projects?extra=1', $body)->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
            ->put(self::BASE.'/projects', $body, ['HTTPS' => 'on'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->assertSame(0, GestionIaProject::query()->count());
    }

    public function test_a_validation_error_never_echoes_a_sent_text(): void
    {
        $body = (string) $this->publish([$this->office('ejemplo', ['milestones' => [$this->milestone('meta', [
            'title' => 'TEXTO-DISTINTIVO', 'status' => 'DISTINTIVO-ESTADO', 'progress' => 100,
        ])]])])->assertStatus(422)->getContent();

        $this->assertStringNotContainsString('DISTINTIVO', $body);
    }
}
