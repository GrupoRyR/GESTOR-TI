<?php

namespace Tests\Feature\Mail;

use App\Mail\GestionIa\GiaPreview;
use App\Models\AppRequest;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * G4 U3: `mail:preview` renders every Gestión IA notice from invented in-memory data (models made, never saved), so it
 * works on an empty database and writes nothing.
 */
class PreviewGestionIaMailTest extends TestCase
{
    use RefreshDatabase;

    private const APP_URL = 'https://tracker.example.test';

    /** @var array<string, string> kind => a text only that e-mail shows */
    private const KINDS = [
        'gia-delivery-owner' => 'Nueva entrega',
        'gia-delivery-area' => 'Tus pruebas',
        'gia-delivery-ti' => 'Informe técnico',
        'gia-rollback' => 'Vuelta atrás',
        'gia-check-failed' => 'Una prueba no funciona',
        'gia-request-por_aprobar' => 'por aprobar',
        'gia-request-por_autorizar' => 'por autorizar',
        'gia-request-con_preguntas' => 'Tienes preguntas por responder',
        'gia-request-rechazada' => 'fue rechazada',
        'gia-request-desplegada' => 'ya está en la app',
        'gia-request-verificada' => 'quedó verificada',
        'gia-reminder' => 'esperan tu verificación',
        'gia-escalation' => 'Pruebas sin verificar',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::APP_URL]);
        Queue::fake();
        Http::fake();
    }

    public function test_each_gestion_ia_kind_renders_with_invented_data_on_an_empty_database(): void
    {
        foreach (self::KINDS as $kind => $text) {
            $this->assertSame(0, Artisan::call('mail:preview', ['kind' => $kind]), $kind);
            $html = Artisan::output();

            $this->assertStringContainsString('<html lang="es"', $html, $kind);
            $this->assertStringContainsString($text, $html, $kind);
            $this->assertStringContainsString('App de ejemplo', $html, $kind);
            $this->assertStringNotContainsString('lista de notificaciones', $html, $kind);
            preg_match_all('/href="([^"]+)"/', $html, $links);
            $this->assertNotEmpty($links[1], $kind);
            foreach ($links[1] as $link) {
                $this->assertStringStartsWith(self::APP_URL.'/', $link, $kind);
            }
            $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9._%+-]+@(?!example\.test)[A-Za-z0-9.-]+\.[a-z]{2,}/', $html, $kind);
        }
    }

    public function test_it_is_read_only(): void
    {
        $tables = ['outbound_emails', 'deployments', 'deployment_checks', 'app_requests', 'apps', 'project_roles', 'project_role_members', 'users', 'audit_log'];
        TrackedApp::factory()->create(['code' => 'APP-01']);
        $before = array_map(fn (string $table) => DB::table($table)->count(), array_combine($tables, $tables));

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|drop|alter)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        foreach (array_keys(self::KINDS) as $kind) {
            Artisan::call('mail:preview', ['kind' => $kind, 'code' => 'APP-01']);
        }

        $this->assertSame([], $writes);
        $this->assertSame($before, array_map(fn (string $table) => DB::table($table)->count(), array_combine($tables, $tables)));
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame(0, Deployment::query()->count() + DeploymentCheck::query()->count() + AppRequest::query()->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_the_request_previews_never_read_a_real_question_or_version(): void
    {
        // A real request with the preview's in-memory id, a real coordinator question and a real delivery.
        $app = TrackedApp::factory()->create(['code' => 'APP-01']);
        $deployment = Deployment::factory()->for($app, 'app')->create(['version' => 'f00dfee']);
        DB::table('app_requests')->insert(['id' => 55] + AppRequest::factory()->for($app, 'app')->make([
            'status' => AppRequest::STATUS_QUESTIONS,
            'deployment_id' => $deployment->id,
        ])->getAttributes());
        DB::table('app_request_messages')->insert([
            'app_request_id' => 55,
            'side' => 'coordinator',
            'body' => 'Pregunta real del coordinador que no debe salir.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $reads = [];
        DB::listen(function ($query) use (&$reads): void {
            if (preg_match('/\b(app_request_messages|deployments)\b/i', $query->sql) === 1) {
                $reads[] = $query->sql;
            }
        });

        $this->assertSame(0, Artisan::call('mail:preview', ['kind' => 'gia-request-con_preguntas']));
        $questions = Artisan::output();
        $this->assertSame(0, Artisan::call('mail:preview', ['kind' => 'gia-request-desplegada']));
        $deployed = Artisan::output();

        $this->assertStringNotContainsString('Pregunta real del coordinador', $questions);
        $this->assertStringContainsString(e(GiaPreview::QUESTION), $questions);
        $this->assertStringNotContainsString('f00dfee', $deployed);
        $this->assertStringContainsString(GiaPreview::VERSION, $deployed);
        $this->assertSame([], $reads);
    }

    public function test_the_owner_tasks_preview_shows_invented_counts_without_touching_the_database(): void
    {
        $writes = [];
        $tasksRead = [];
        DB::listen(function ($query) use (&$writes, &$tasksRead): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|drop|alter)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
            if (preg_match('/\b(gestion_ia_tasks|settings|users)\b/i', $query->sql) === 1) {
                $tasksRead[] = $query->sql;
            }
        });

        $this->assertSame(0, Artisan::call('mail:preview', ['kind' => 'gia-owner-tasks']));
        $html = Artisan::output();

        $this->assertStringContainsString('<html lang="es"', $html);
        $this->assertStringContainsString('tareas fáciles', $html);
        $this->assertStringContainsString('pendientes en total', $html);
        $this->assertStringContainsString('href="'.self::APP_URL.'/gestion-ia/pendientes"', $html);
        preg_match_all('/href="([^"]+)"/', $html, $links);
        foreach ($links[1] as $link) {
            $this->assertStringStartsWith(self::APP_URL.'/', $link);
        }
        $this->assertSame([], $writes);
        $this->assertSame([], $tasksRead);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_the_bridge_silent_preview_shows_an_invented_time_without_touching_the_database(): void
    {
        $writes = [];
        $reads = [];
        DB::listen(function ($query) use (&$writes, &$reads): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|drop|alter)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
            if (preg_match('/\b(gestion_ia_tokens|gestion_ia_bridge_events|users)\b/i', $query->sql) === 1) {
                $reads[] = $query->sql;
            }
        });

        $this->assertSame(0, Artisan::call('mail:preview', ['kind' => 'gia-bridge-silent']));
        $html = Artisan::output();

        $this->assertStringContainsString('<html lang="es"', $html);
        $this->assertStringContainsString('eres administrador de Gestión IA en Gestión TI.', $html);
        $this->assertStringNotContainsString('el Tracker', $html);
        $this->assertStringContainsString('El centro dejó de consultar Gestión TI', $html);
        $this->assertStringContainsString('Última consulta: <strong>'.GiaPreview::BRIDGE_LAST_CALL.'</strong>', $html);
        $this->assertStringContainsString('más de 15 minutos', $html);
        $this->assertStringNotContainsString('trk_gia_', $html);
        $this->assertSame([], $writes);
        $this->assertSame([], $reads);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_an_unknown_kind_lists_the_gestion_ia_kinds(): void
    {
        $this->assertSame(1, Artisan::call('mail:preview', ['kind' => 'gia-nope']));

        $output = Artisan::output();
        $this->assertStringContainsString('gia-owner-tasks', $output);
        $this->assertStringContainsString('gia-bridge-silent', $output);
        foreach (array_keys(self::KINDS) as $kind) {
            $this->assertStringContainsString($kind, $output);
        }
    }
}
