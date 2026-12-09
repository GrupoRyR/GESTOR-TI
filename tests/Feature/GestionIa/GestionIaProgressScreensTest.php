<?php

namespace Tests\Feature\GestionIa;

use App\Models\Company;
use App\Models\Correction;
use App\Models\GestionIaMilestone;
use App\Models\GestionIaProgressSnapshot;
use App\Models\GestionIaTask;
use App\Models\Setting;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\GestionIa\ProgressBoard;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\BuildsProgressBoard;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G6b «Progreso»: the overview, one project's page and the clean view. Who may open them (the existing `view-gestion-ia`
 * gate, nothing new), the traffic-light rule, archived data hidden, an office without app, the empty board, the escaping
 * of the hub's texts, the `pendiente` link shown done and the trend from the weekly history. Invented data only.
 */
class GestionIaProgressScreensTest extends TestCase
{
    use BuildsProgressBoard;
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private Company $segurex;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
        // Wednesday 9 December 2026, Bogotá: the week starts on Monday the 7th.
        $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'America/Bogota'));
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function as(string $role): User
    {
        $user = User::factory()->{$role}()->create();
        $this->signIn($user, $this->segurex);

        return $user;
    }

    private function asOwner(): User
    {
        $user = User::factory()->admin()->create();
        Setting::query()->updateOrCreate(['key' => Settings::GESTION_IA_OWNER], ['value' => (string) $user->id]);
        $this->signIn($user, $this->segurex);

        return $user;
    }

    /** @return list<string> */
    private function screens(string $office = 'ventas'): array
    {
        return [
            route('gestion-ia.progress.index'),
            route('gestion-ia.progress.show', $office),
            route('gestion-ia.progress.present'),
        ];
    }

    /** The markup of one card or row: from the element that names the office to the next one. */
    private function block(TestResponse $response, string $office): string
    {
        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/data-office="'.preg_quote($office, '/').'"/', $html);
        preg_match('/data-office="'.preg_quote($office, '/').'"(.*?)(?=data-office="|<\/main>)/s', $html, $match);

        return $match[1] ?? '';
    }

    // ---- Access ---------------------------------------------------------------------------------------------------

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->office('ventas', 'Panel de ventas');

        foreach ($this->screens() as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
    }

    public function test_admin_and_gerencia_open_every_progress_screen(): void
    {
        $this->office('ventas', 'Panel de ventas');

        foreach (['admin', 'gerencia'] as $role) {
            $this->as($role);
            foreach ($this->screens() as $url) {
                $this->get($url)->assertOk()->assertSee('Panel de ventas');
            }
        }
    }

    public function test_a_role_without_view_gestion_ia_gets_403(): void
    {
        $this->office('ventas', 'Panel de ventas');

        foreach (['owner', 'reader'] as $role) {
            $this->as($role);
            foreach ($this->screens() as $url) {
                $this->get($url)->assertForbidden();
            }
        }
    }

    public function test_the_gestion_ia_tabs_link_to_progreso(): void
    {
        $this->office('ventas', 'Panel de ventas');
        $this->as('gerencia');

        $this->get(route('gestion-ia.deployments.index'))->assertOk()
            ->assertSee(route('gestion-ia.progress.index'), false);
        $this->get(route('gestion-ia.progress.index'))->assertOk()
            ->assertSee(route('gestion-ia.progress.present'), false);
    }

    // ---- Traffic light --------------------------------------------------------------------------------------------

    public function test_the_traffic_light_is_red_for_a_third_party_amber_for_the_user_an_office_or_a_decision_and_green_otherwise(): void
    {
        $red = $this->office('rojo', 'Oficina roja');
        $this->milestone($red, 'espera-usuario', 'Hito que espera al usuario', GestionIaMilestone::STATUS_BLOCKED, 40, $this->blockedBy('user'));
        $this->milestone($red, 'tercero', 'Hito frenado por un tercero', GestionIaMilestone::STATUS_BLOCKED, 30, $this->blockedBy('external', 'Banco de ejemplo', 'No habilita el entorno de pruebas.'));

        foreach (['user' => 'usuario', 'office' => 'oficina', 'decision' => 'decision'] as $kind => $office) {
            $amber = $this->office($office, 'Oficina '.$office);
            $this->milestone($amber, 'hito', 'Hito en espera', GestionIaMilestone::STATUS_BLOCKED, 20, $this->blockedBy($kind));
            $this->milestone($amber, 'otro', 'Hito en curso', GestionIaMilestone::STATUS_IN_PROGRESS, 50);
        }

        $green = $this->office('verde', 'Oficina verde');
        $this->milestone($green, 'curso', 'Hito en curso', GestionIaMilestone::STATUS_IN_PROGRESS, 60);
        $this->milestone($green, 'hecho', 'Hito hecho', GestionIaMilestone::STATUS_DONE, 100);
        $this->milestone($green, 'plan', 'Hito planeado', GestionIaMilestone::STATUS_PLANNED, 0);
        // An archived milestone blocked by a third party changes nothing.
        $this->milestone($green, 'viejo', 'Hito archivado', GestionIaMilestone::STATUS_BLOCKED, 10, $this->blockedBy('external'), [], ['archived_at' => now()]);

        $this->as('gerencia');
        $response = $this->get(route('gestion-ia.progress.index'))->assertOk();

        $expected = ['rojo' => 'crit', 'usuario' => 'warn', 'oficina' => 'warn', 'decision' => 'warn', 'verde' => 'good'];
        foreach ($expected as $office => $light) {
            $card = $this->block($response, $office);
            $this->assertStringContainsString('data-light="'.$light.'"', $card, $office);
            // A word and an icon as well as the colour.
            $this->assertStringContainsString(ProgressBoard::WORDS[$light], $card, $office);
            $this->assertStringContainsString('data-icon="'.$light.'"', $card, $office);
        }

        // The red card's main blocker is the third party, in one sentence, with who and since when.
        $card = $this->block($response, 'rojo');
        $this->assertStringContainsString('No habilita el entorno de pruebas.', $card);
        $this->assertStringContainsString('Banco de ejemplo', $card);
        $this->assertStringContainsString('8 días', $card);

        // Red first, then amber, then green.
        $response->assertSeeInOrder(['data-office="rojo"', 'data-office="decision"', 'data-office="verde"'], false);
    }

    public function test_the_percent_is_the_average_of_the_active_milestones(): void
    {
        $project = $this->office('ventas', 'Panel de ventas');
        $this->milestone($project, 'uno', 'Uno', GestionIaMilestone::STATUS_DONE, 100);
        $this->milestone($project, 'dos', 'Dos', GestionIaMilestone::STATUS_IN_PROGRESS, 33);
        $this->milestone($project, 'tres', 'Tres', GestionIaMilestone::STATUS_PLANNED, 0, null, [], ['archived_at' => now()]);

        $this->as('admin');
        $card = $this->block($this->get(route('gestion-ia.progress.index')), 'ventas');

        $this->assertStringContainsString('data-percent="67"', $card);
    }

    // ---- Archived, empty, no app ----------------------------------------------------------------------------------

    public function test_archived_offices_and_milestones_never_show(): void
    {
        $active = $this->office('ventas', 'Panel de ventas');
        $this->milestone($active, 'vivo', 'Hito vigente', GestionIaMilestone::STATUS_IN_PROGRESS, 50);
        $this->milestone($active, 'viejo', 'Hito archivado de prueba', GestionIaMilestone::STATUS_IN_PROGRESS, 10, null, [], ['archived_at' => now()]);
        $archived = $this->office('cerrada', 'Oficina archivada de prueba', [], ['archived_at' => now()]);
        $this->milestone($archived, 'hito', 'Hito de oficina archivada', GestionIaMilestone::STATUS_IN_PROGRESS, 50);

        $this->as('admin');
        foreach ([route('gestion-ia.progress.index'), route('gestion-ia.progress.present')] as $url) {
            $this->get($url)->assertOk()->assertSee('Panel de ventas')
                ->assertDontSee('Oficina archivada de prueba')->assertDontSee('Hito de oficina archivada');
        }
        $this->get(route('gestion-ia.progress.show', 'ventas'))->assertOk()
            ->assertSee('Hito vigente')->assertDontSee('Hito archivado de prueba');
        $this->get(route('gestion-ia.progress.show', 'cerrada'))->assertNotFound();
    }

    public function test_the_empty_board_shows_a_clear_state_on_every_screen(): void
    {
        $this->as('gerencia');

        $this->get(route('gestion-ia.progress.index'))->assertOk()->assertSee('Todavía no hay proyectos publicados');
        $this->get(route('gestion-ia.progress.present'))->assertOk()->assertSee('Todavía no hay proyectos publicados');
        $this->get(route('gestion-ia.progress.show', 'ventas'))->assertNotFound();

        // An office without milestones yet.
        $this->office('ventas', 'Panel de ventas');
        $this->get(route('gestion-ia.progress.index'))->assertOk()->assertSee('La oficina todavía no publicó sus hitos.');
        $this->get(route('gestion-ia.progress.show', 'ventas'))->assertOk()->assertSee('Esta oficina todavía no publicó sus hitos.');
    }

    public function test_an_office_without_app_shows_its_progress_and_tasks_without_kanban(): void
    {
        $project = $this->office('tesoreria', 'Tesorería');
        $this->milestone($project, 'flujo', 'Flujo de caja semanal', GestionIaMilestone::STATUS_IN_PROGRESS, 35);
        GestionIaTask::factory()->count(3)->create(['office' => 'tesoreria']);
        GestionIaTask::factory()->done()->create(['office' => 'tesoreria']);
        // A code the Tracker does not know joins nothing either.
        $this->office('portal', 'Portal de clientes', ['APP-404']);

        $this->as('admin');
        $response = $this->get(route('gestion-ia.progress.index'))->assertOk();
        $card = $this->block($response, 'tesoreria');
        $this->assertStringContainsString('Sin app registrada todavía', $card);
        $this->assertStringContainsString('data-tasks="3"', $card);
        $this->assertStringContainsString('data-percent="35"', $card);
        $this->assertStringNotContainsString('data-kanban', $card);
        $this->assertStringContainsString('Sin app registrada todavía', $this->block($response, 'portal'));

        $this->get(route('gestion-ia.progress.show', 'tesoreria'))->assertOk()
            ->assertSee('Flujo de caja semanal')
            ->assertSee('Sin app registrada todavía')
            ->assertDontSee('Tablero de la app');
    }

    public function test_the_kanban_counts_the_open_items_of_every_known_app(): void
    {
        $one = TrackedApp::factory()->create(['code' => 'APP-90', 'name' => 'Ventas web']);
        $two = TrackedApp::factory()->create(['code' => 'APP-91', 'name' => 'Ventas móvil']);
        $other = TrackedApp::factory()->create(['code' => 'APP-92']);
        Correction::factory()->count(2)->create(['app_id' => $one->id, 'kind' => Correction::KIND_CORRECTION]);
        Correction::factory()->create(['app_id' => $one->id, 'kind' => Correction::KIND_NOVELTY, 'stage' => Correction::STAGE_IN_REVIEW]);
        Correction::factory()->create(['app_id' => $two->id, 'kind' => Correction::KIND_NOVELTY]);
        Correction::factory()->done()->create(['app_id' => $one->id]);
        Correction::factory()->count(5)->create(['app_id' => $other->id]);

        // Codes in any case and repeated count once.
        $this->office('ventas', 'Panel de ventas', ['app-90', 'APP-91', 'APP-90', 'APP-404']);
        GestionIaTask::factory()->create(['office' => 'ventas']);

        $this->as('gerencia');
        $card = $this->block($this->get(route('gestion-ia.progress.index')), 'ventas');
        $this->assertStringContainsString('data-kanban="4"', $card);
        $this->assertStringContainsString('data-tasks="1"', $card);

        $this->get(route('gestion-ia.progress.show', 'ventas'))->assertOk()
            ->assertSee('Tablero de la app')
            ->assertSee('Ventas web')->assertSee('Ventas móvil')
            ->assertSee('data-kind-count="correccion:2"', false)
            ->assertSee('data-kind-count="novedad:2"', false)
            ->assertSee('data-stage-count="en_revision:1"', false)
            ->assertSee('data-deployed="1"', false);
    }

    // ---- One project ----------------------------------------------------------------------------------------------

    public function test_a_blocked_milestone_shows_why_who_and_since_when(): void
    {
        $project = $this->office('ventas', 'Panel de ventas');
        $this->milestone($project, 'alertas', 'Alertas por mensajería', GestionIaMilestone::STATUS_BLOCKED, 60,
            $this->blockedBy('external', 'Proveedor de mensajería', 'No entrega las credenciales del canal de prueba.', '2026-11-28'),
            [['title' => 'Pedir credenciales del canal', 'owner' => 'coordinator', 'status' => 'done'],
                ['title' => 'Entregar credenciales', 'owner' => 'external', 'status' => 'pending'],
                ['title' => 'Confirmar cartera por zona', 'owner' => 'cartera', 'status' => 'in_progress']]);
        $this->office('cartera', 'Cartera');

        $this->as('gerencia');
        $this->get(route('gestion-ia.progress.show', 'ventas'))->assertOk()
            ->assertSee('Alertas por mensajería')
            ->assertSee('¿Por qué está frenado?')
            ->assertSee('Proveedor de mensajería')
            ->assertSee('No entrega las credenciales del canal de prueba.')
            ->assertSee('28 nov 2026')
            ->assertSee('11 días')
            ->assertSee('1 de 3 pasos hechos')
            ->assertSee('Coordinador')->assertSee('Externo')->assertSee('Oficina Cartera');
    }

    public function test_a_step_linked_to_a_done_task_shows_done(): void
    {
        $project = $this->office('ventas', 'Panel de ventas');
        $this->milestone($project, 'metas', 'Metas por zona', GestionIaMilestone::STATUS_IN_PROGRESS, 50, null, [
            ['title' => 'Aprobar el texto de las alertas', 'owner' => 'user', 'status' => 'pending', 'pendiente' => 'tarea-hecha'],
            ['title' => 'Enviar el archivo de metas', 'owner' => 'user', 'status' => 'pending', 'pendiente' => 'tarea-abierta'],
        ]);
        GestionIaTask::factory()->done(GestionIaTask::DONE_BY_TRACKER)->create(['external_id' => 'tarea-hecha', 'office' => 'ventas']);
        GestionIaTask::factory()->create(['external_id' => 'tarea-abierta', 'office' => 'ventas']);

        $this->as('gerencia');
        $html = $this->get(route('gestion-ia.progress.show', 'ventas'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-step-status="done"(?:(?!<\/li>).)*Aprobar el texto de las alertas/s', $html);
        $this->assertMatchesRegularExpression('/data-step-status="pending"(?:(?!<\/li>).)*Enviar el archivo de metas/s', $html);
        $this->assertStringContainsString('1 de 2 pasos hechos', $html);
        // The stored step keeps what the hub sent.
        $this->assertSame('pending', GestionIaMilestone::query()->sole()->steps[0]['status']);
    }

    public function test_only_the_owner_sees_the_titles_of_the_tasks_others_see_the_count(): void
    {
        $project = $this->office('ventas', 'Panel de ventas');
        $this->milestone($project, 'metas', 'Metas por zona', GestionIaMilestone::STATUS_IN_PROGRESS, 50, null, [
            ['title' => 'Enviar el archivo de metas', 'owner' => 'user', 'status' => 'pending', 'pendiente' => 'tarea-abierta'],
        ]);
        $task = GestionIaTask::factory()->create(['external_id' => 'tarea-abierta', 'office' => 'ventas', 'title' => 'Título privado de la tarea']);

        $this->as('gerencia');
        $this->get(route('gestion-ia.progress.show', 'ventas'))->assertOk()
            ->assertSee('data-tasks="1"', false)
            ->assertDontSee('Título privado de la tarea')
            ->assertDontSee(route('gestion-ia.tasks.index'), false);

        $this->asOwner();
        $this->get(route('gestion-ia.progress.show', 'ventas'))->assertOk()
            ->assertSee('Tus pendientes en esta oficina')
            ->assertSee('Título privado de la tarea')
            ->assertSee(route('gestion-ia.tasks.index').'#tarea-'.$task->id, false);
    }

    // ---- Escaping ---------------------------------------------------------------------------------------------------

    public function test_every_text_of_the_hub_is_printed_escaped(): void
    {
        $hostile = '<script>alert("x")</script><img src=x onerror=alert(1)>';
        $project = $this->office('ventas', 'Nombre '.$hostile, [], ['summary' => 'Resumen '.$hostile]);
        $this->milestone($project, 'alertas', 'Hito '.$hostile, GestionIaMilestone::STATUS_BLOCKED, 30,
            $this->blockedBy('external', 'Quien '.$hostile, 'Motivo '.$hostile),
            [['title' => 'Paso '.$hostile, 'owner' => 'external', 'status' => 'pending']]);
        $this->milestone($project, 'otro', 'Otro '.$hostile, GestionIaMilestone::STATUS_PLANNED, 0);

        $this->as('admin');
        foreach ($this->screens() as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee('<script>alert', false)
                ->assertDontSee('<img src=x', false)
                ->assertSee('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', false);
        }
    }

    // ---- Clean view and trend ---------------------------------------------------------------------------------------

    public function test_the_clean_view_is_read_only_business_language_and_shows_the_trend(): void
    {
        $project = $this->office('ventas', 'Panel de ventas');
        $this->milestone($project, 'uno', 'Uno', GestionIaMilestone::STATUS_IN_PROGRESS, 30);
        $this->milestone($project, 'dos', 'Dos', GestionIaMilestone::STATUS_BLOCKED, 40, $this->blockedBy('external', 'Banco de ejemplo', 'No habilita el entorno de pagos.'));
        $this->snapshot($project->id, '2026-11-23', 10);
        $this->snapshot($project->id, '2026-11-30', 20);
        // This week's own row is not «a week ago».
        $this->snapshot($project->id, '2026-12-07', 33);

        $other = $this->office('bodega', 'Bodega');
        $this->milestone($other, 'conteo', 'Conteos', GestionIaMilestone::STATUS_IN_PROGRESS, 80);

        $this->as('gerencia');
        $response = $this->get(route('gestion-ia.progress.present'))->assertOk()
            ->assertSee('Avance de los proyectos de tecnología')
            ->assertSee('Detenido por un tercero')
            ->assertSee('Avanza según lo previsto')
            ->assertSee('Solo lectura')
            ->assertDontSee('<form', false);

        $row = $this->block($response, 'ventas');
        $this->assertStringContainsString('hace una semana: 20 %', $row);
        $this->assertStringContainsString('hoy: 35 %', $row);
        $this->assertStringContainsString('No habilita el entorno de pagos.', $row);
        $this->assertStringContainsString('Sin historial todavía', $this->block($response, 'bodega'));

        // The same trend on the overview card and the project page.
        $this->assertStringContainsString('hace una semana: 20 %', $this->block($this->get(route('gestion-ia.progress.index')), 'ventas'));
        $this->get(route('gestion-ia.progress.show', 'ventas'))->assertSee('hace una semana: 20 %');
    }

    public function test_reading_the_screens_writes_nothing(): void
    {
        $project = $this->office('ventas', 'Panel de ventas');
        $this->milestone($project, 'uno', 'Uno', GestionIaMilestone::STATUS_IN_PROGRESS, 30);

        $this->as('admin');
        foreach ($this->screens() as $url) {
            $this->get($url)->assertOk();
        }

        $this->assertSame(0, GestionIaProgressSnapshot::query()->count());
    }

    private function snapshot(int $projectId, string $week, int $progress, string $milestone = '', string $state = 'good'): void
    {
        $row = new GestionIaProgressSnapshot;
        $row->forceFill(['week_start' => $week, 'project_id' => $projectId, 'milestone_external_id' => $milestone, 'progress' => $progress, 'state' => $state])->save();
    }
}
