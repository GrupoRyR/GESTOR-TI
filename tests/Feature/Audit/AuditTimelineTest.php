<?php

namespace Tests\Feature\Audit;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Audit\AuditTimeline;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\WithoutAuditTriggers;
use Tests\Feature\Tracker\TrackerAccessTest;
use Tests\Feature\Tracker\TrackerTestCase;

class AuditTimelineTest extends TrackerTestCase
{
    use WithoutAuditTriggers;

    /** The app starts with an empty history: the factory's own "created" entry is dropped. */
    private function makeApp(string $code = 'APP-05'): TrackedApp
    {
        $app = TrackedApp::factory()->create(['code' => $code, 'name' => 'Gestor Cartera']);
        $this->withoutAuditTriggers();
        DB::table('audit_log')->delete();

        return $app;
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function log(TrackedApp $app, string $event, array $old, array $new, ?User $user = null, string $at = '2026-11-04 13:30:00'): AuditEntry
    {
        return AuditEntry::factory()->create([
            'auditable_type' => $app->getMorphClass(),
            'auditable_id' => $app->id,
            'app_id' => $app->id,
            'user_id' => $user?->id,
            'event' => $event,
            'old_values' => $old,
            'new_values' => $new,
            'created_at' => $at,
        ]);
    }

    private function logComment(TrackedApp $app, string $body, ?User $user = null, string $at = '2026-11-04 13:30:00'): AuditEntry
    {
        $comment = Comment::factory()->for($app, 'app')->create(['body' => $body, 'user_id' => $user?->id]);
        DB::table('audit_log')->where('auditable_type', $comment->getMorphClass())->where('auditable_id', $comment->id)->delete();

        return AuditEntry::factory()->create([
            'auditable_type' => $comment->getMorphClass(),
            'auditable_id' => $comment->id,
            'app_id' => $app->id,
            'user_id' => $user?->id,
            'event' => 'created',
            'old_values' => [],
            'new_values' => ['comment_id' => $comment->id, 'kind' => 'comment', 'body' => $body],
            'created_at' => $at,
        ]);
    }

    /** The history section as plain text with collapsed whitespace. */
    private function timelineText(string $html): string
    {
        $this->assertSame(1, preg_match('/<section id="historial".*?<\/section>/s', $html, $match), 'History section not found.');

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($match[0]), ENT_QUOTES | ENT_HTML5)));
    }

    private function timelineHtml(string $html): string
    {
        preg_match('/<section id="historial".*?<\/section>/s', $html, $match);

        return $match[0];
    }

    private function show(TrackedApp $app): string
    {
        return $this->get(route('apps.show', $app))->assertOk()->getContent();
    }

    public function test_an_app_without_history_says_so(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $text = $this->timelineText($this->show($app));

        $this->assertStringContainsString('Historial de cambios', $text);
        $this->assertStringContainsString('Aún no hay cambios registrados.', $text);
        $this->assertStringNotContainsString('registro de auditoría', $text);
    }

    public function test_entries_are_listed_newest_first_with_actor_and_bogota_time(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $ana = User::factory()->create(['name' => 'Ana Pérez']);
        // Timestamps are stored in the app timezone (America/Bogota), so they show as they are.
        $this->log($app, 'updated', ['progress' => 10], ['progress' => 20], $ana, '2026-11-04 08:30:00');
        $this->log($app, 'updated', ['progress' => 20], ['progress' => 30], null, '2026-11-04 21:05:00');

        $html = $this->show($app);
        $text = $this->timelineText($html);

        $this->assertLessThan(strpos($text, '04/11/2026 08:30'), strpos($text, '04/11/2026 21:05'));
        $this->assertStringContainsString('Ana Pérez', $text);
        $this->assertStringContainsString('Sistema', $text);
        $this->assertStringContainsString('<time datetime="2026-11-04T08:30:00-05:00">04/11/2026 08:30</time>', $html);
        $this->assertStringContainsString('<time datetime="2026-11-04T21:05:00-05:00">04/11/2026 21:05</time>', $html);
    }

    public function test_updated_entries_read_in_spanish_with_labels_and_formatted_values(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $owner = User::factory()->create(['name' => 'Luis Gómez']);
        $this->log($app, 'updated', [
            'name' => 'Viejo', 'status' => 'pendiente', 'progress' => 10, 'priority_rank' => null, 'priority_tier' => 'mediano',
            'owner_name' => 'Equipo A', 'target_date' => '2027-05-01', 'areas' => ['Ventas', 'Cartera'],
            'description' => null, 'next_step' => 'Uno', 'pending_corrections' => '', 'expected_impact' => 'Poco',
            'risk_governance' => 'Bajo', 'company_scope' => 'sgx', 'origin' => 'ti', 'possible_duplicate' => false,
            'owner_user_id' => null,
        ], [
            'name' => 'Nuevo', 'status' => 'en_desarrollo', 'progress' => 40, 'priority_rank' => 3, 'priority_tier' => 'inmediato',
            'owner_name' => 'Equipo B', 'target_date' => '2027-06-15', 'areas' => ['Ventas', 'TI'],
            'description' => 'Detalle', 'next_step' => 'Dos', 'pending_corrections' => 'Arreglar', 'expected_impact' => 'Mucho',
            'risk_governance' => 'Alto', 'company_scope' => 'grupo', 'origin' => 'claude', 'possible_duplicate' => true,
            'owner_user_id' => $owner->id,
        ]);

        $text = $this->timelineText($this->show($app));

        foreach ([
            'Nombre: Viejo → Nuevo',
            'Estado: Pendiente → En desarrollo',
            'Avance: 10% → 40%',
            'Prioridad: vacío → #3',
            'Plazo: Mediano plazo → Ejecutar inmediato',
            'Responsable: Equipo A → Equipo B',
            'Fecha objetivo: 01/05/2027 → 15/06/2027',
            'Áreas: Ventas, Cartera → Ventas, TI',
            'Descripción: vacío → Detalle',
            'Siguiente paso: Uno → Dos',
            'Correcciones pendientes: vacío → Arreglar',
            'Impacto esperado: Poco → Mucho',
            'Riesgo y gobernanza: Bajo → Alto',
            'Empresa: SGX → Ambas empresas',
            'Origen: TI → Claude',
            'Posible duplicado: No → Sí',
            'Responsable (usuario): vacío → Luis Gómez',
        ] as $line) {
            $this->assertStringContainsString($line, $text);
        }
        $this->assertStringContainsString('Modificó la aplicación', $text);
    }

    public function test_unknown_and_legacy_values_are_printed_escaped_not_dropped(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $this->log($app, 'updated', ['status' => 'archivada', 'priority_tier' => '<i>urgente</i>', 'owner_user_id' => 999999], [
            'status' => 'produccion', 'priority_tier' => 'corto', 'owner_user_id' => 888888,
        ]);

        $html = $this->show($app);
        $text = $this->timelineText($html);

        $this->assertStringContainsString('Estado: archivada → Producción', $text);
        $this->assertStringContainsString('Plazo: <i>urgente</i> → Corto plazo', $text);
        $this->assertStringContainsString('&lt;i&gt;urgente&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('<i>urgente</i>', $html);
        $this->assertStringContainsString('Responsable (usuario): Usuario #999999 → Usuario #888888', $text);
    }

    public function test_the_shift_marker_of_a_reordered_rank_is_not_shown_as_a_field(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $this->log($app, 'updated', ['priority_rank' => 2], ['priority_rank' => 3, 'shift' => true]);

        $text = $this->timelineText($this->show($app));

        $this->assertStringContainsString('Prioridad: #2 → #3', $text);
        $this->assertStringNotContainsString('shift', $text);
    }

    public function test_every_audited_column_has_a_spanish_label(): void
    {
        foreach (TrackedApp::AUDITED_COLUMNS as $column) {
            $this->assertArrayHasKey($column, AuditTimeline::LABELS, "Audited column [$column] has no label.");
            $this->assertNotSame('', AuditTimeline::LABELS[$column]);
        }
    }

    public function test_a_column_without_a_label_still_shows_a_line_with_its_escaped_key(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $this->log($app, 'updated', ['future_col' => 'a', '<b>x</b>' => null], ['future_col' => 'b', '<b>x</b>' => 'c', 'progress' => 5]);
        $this->log($app, 'created', [], ['future_col' => 'z']);

        $html = $this->show($app);
        $text = $this->timelineText($html);

        $this->assertStringContainsString('future_col: a → b', $text);
        $this->assertStringContainsString('<b>x</b>: vacío → c', $text);
        $this->assertStringContainsString('Avance: vacío → 5%', $text);
        $this->assertStringContainsString('future_col: z', $text);
        $this->assertStringNotContainsString('<b>x</b>', $this->timelineHtml($html));
    }

    public function test_malformed_stored_json_does_not_break_the_page(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $this->log($app, 'updated', [], []);
        DB::table('audit_log')->update(['old_values' => '"just a string"', 'new_values' => '[1,2,[3]]']);
        $this->log($app, 'weird-event', ['progress' => ['nested' => 'x']], ['progress' => 5]);

        $this->get(route('apps.show', $app))->assertOk();
    }

    public function test_long_texts_are_truncated_in_the_timeline_only(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $long = str_repeat('abcdefghij', 30);
        $entry = $this->log($app, 'updated', ['description' => $long], ['description' => $long.'Z']);

        $text = $this->timelineText($this->show($app));

        $this->assertStringContainsString(str_repeat('abcdefghij', 12).'…', $text);
        $this->assertStringNotContainsString(str_repeat('abcdefghij', 13), $text);
        $this->assertSame($long.'Z', $entry->fresh()->new_values['description']);
    }

    public function test_created_entries_list_the_initial_values_without_noise(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $this->log($app, 'created', [], [
            'code' => 'APP-05', 'name' => 'Gestor Cartera', 'status' => 'pendiente', 'progress' => 0,
            'description' => null, 'areas' => [], 'possible_duplicate' => false, 'priority_rank' => null,
        ]);

        $text = $this->timelineText($this->show($app));

        $this->assertStringContainsString('Creó la aplicación', $text);
        $this->assertStringContainsString('Nombre: Gestor Cartera', $text);
        $this->assertStringContainsString('Estado: Pendiente', $text);
        $this->assertStringNotContainsString('Descripción', $text);
        $this->assertStringNotContainsString('vacío', $text);
        $this->assertStringNotContainsString('→', $text);
    }

    public function test_comment_entries_show_a_short_excerpt(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $ana = User::factory()->create(['name' => 'Ana Pérez']);
        $this->logComment($app, 'Revisar con Cartera', $ana);
        $this->logComment($app, str_repeat('palabra ', 40), $ana, '2026-11-04 14:00:00');

        $text = $this->timelineText($this->show($app));

        $this->assertSame(2, substr_count($text, 'Agregó un comentario'));
        $this->assertStringContainsString('«Revisar con Cartera»', $text);
        $this->assertStringContainsString('…»', $text);
        $this->assertStringNotContainsString(str_repeat('palabra ', 20), $text);
    }

    public function test_correction_entries_read_in_spanish_with_a_short_excerpt(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $ana = User::factory()->create(['name' => 'Ana Pérez']);
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);
        DB::table('audit_log')->delete();
        $entry = fn (string $event, array $old, array $new, string $at) => AuditEntry::factory()->create([
            'auditable_type' => $correction->getMorphClass(),
            'auditable_id' => $correction->id,
            'app_id' => $app->id,
            'user_id' => $ana->id,
            'event' => $event,
            'old_values' => $old,
            'new_values' => $new,
            'created_at' => $at,
        ]);
        $values = ['correction_id' => $correction->id, 'status' => 'pending', 'description' => 'Cambiar el logo'];
        $entry('created', [], $values, '2026-11-04 10:00:00');
        $entry('completed', ['status' => 'pending'], ['status' => 'done'] + $values, '2026-11-04 11:00:00');
        $entry('reopened', ['status' => 'done'], $values, '2026-11-04 12:00:00');
        $entry('deleted', $values, [], '2026-11-04 13:00:00');
        $entry('mystery', [], [], '2026-11-04 14:00:00');

        $text = $this->timelineText($this->show($app));

        foreach ([
            'Agregó una corrección',
            'Marcó una corrección como completada',
            'Reabrió una corrección',
            'Eliminó una corrección',
            'Registró un cambio en una corrección',
        ] as $title) {
            $this->assertSame(1, substr_count($text, $title), $title);
        }
        $this->assertSame(4, substr_count($text, '«Cambiar el logo»'));
        $this->assertStringContainsString('Ana Pérez', $text);
        $this->assertStringNotContainsString('Modificó la aplicación', $text);
    }

    public function test_the_picture_of_a_correction_reads_in_spanish_for_a_correction_and_for_a_novelty(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);
        DB::table('audit_log')->delete();
        $entry = fn (string $event, bool $before, bool $after, string $kind, string $at) => AuditEntry::factory()->create([
            'auditable_type' => $correction->getMorphClass(),
            'auditable_id' => $correction->id,
            'app_id' => $app->id,
            'event' => $event,
            'old_values' => ['correction_id' => $correction->id, 'description' => 'Cambiar el logo', 'kind' => $kind, 'image' => $before],
            'new_values' => ['correction_id' => $correction->id, 'description' => 'Cambiar el logo', 'kind' => $kind, 'image' => $after],
            'created_at' => $at,
        ]);
        $entry('image_added', false, true, 'correccion', '2026-11-04 10:00:00');
        $entry('image_replaced', true, true, 'correccion', '2026-11-04 11:00:00');
        $entry('image_removed', true, false, 'correccion', '2026-11-04 12:00:00');
        $entry('image_added', false, true, 'novedad', '2026-11-04 13:00:00');

        $text = $this->timelineText($this->show($app));

        $this->assertSame(1, substr_count($text, 'Agregó una imagen a la corrección'));
        $this->assertSame(1, substr_count($text, 'Cambió la imagen de la corrección'));
        $this->assertSame(1, substr_count($text, 'Quitó la imagen de la corrección'));
        $this->assertSame(1, substr_count($text, 'Agregó una imagen a la novedad'));
        $this->assertStringNotContainsString('Registró un cambio', $text);
    }

    public function test_old_entries_about_the_text_column_still_render_with_their_label(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $this->log($app, 'updated', ['pending_corrections' => 'Arreglar el logo'], ['pending_corrections' => 'Arreglar el logo y el menú']);
        $this->log($app, 'created', [], ['name' => 'Gestor', 'pending_corrections' => 'Marca de la empresa']);

        $text = $this->timelineText($this->show($app));

        $this->assertStringContainsString('Correcciones pendientes: Arreglar el logo → Arreglar el logo y el menú', $text);
        $this->assertStringContainsString('Correcciones pendientes: Marca de la empresa', $text);
    }

    public function test_only_this_apps_entries_are_shown(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $other = $this->makeApp('APP-06');
        $this->log($app, 'updated', ['name' => 'Mine-old'], ['name' => 'Mine-new']);
        $this->log($other, 'updated', ['name' => 'Other-old'], ['name' => 'Other-new']);
        $this->logComment($other, 'Comentario ajeno');

        $text = $this->timelineText($this->show($app));

        $this->assertStringContainsString('Mine-new', $text);
        $this->assertStringNotContainsString('Other-new', $text);
        $this->assertStringNotContainsString('Comentario ajeno', $text);
    }

    public function test_a_page_holds_the_latest_50_entries_and_points_to_the_older_ones(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        foreach (range(1, 55) as $n) {
            $this->log($app, 'updated', ['progress' => $n - 1], ['progress' => $n], null, sprintf('2026-11-04 10:%02d:00', $n));
        }

        $html = $this->show($app);
        $text = $this->timelineText($html);

        $this->assertSame(50, substr_count($this->timelineHtml($html), 'class="t-event"'));
        $this->assertStringContainsString('Página 1 de 2 · 55 cambios, 50 por página.', $text);
        $this->assertStringContainsString('Cambios anteriores', $text);
        $this->assertStringNotContainsString('Cambios más recientes', $text);
        $this->assertStringContainsString('Avance: 54% → 55%', $text);
        $this->assertStringContainsString('Avance: 5% → 6%', $text);
        $this->assertStringNotContainsString('Avance: 4% → 5%', $text);
    }

    public function test_exactly_50_entries_show_no_note(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        foreach (range(1, 50) as $n) {
            $this->log($app, 'updated', ['progress' => 0], ['progress' => $n]);
        }

        $html = $this->show($app);

        $this->assertSame(50, substr_count($this->timelineHtml($html), 'class="t-event"'));
        $this->assertStringNotContainsString('Página 1 de', $this->timelineText($html));
        $this->assertStringNotContainsString('Cambios anteriores', $this->timelineText($html));
    }

    public function test_hostile_values_are_escaped_and_never_rendered_as_html(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $evil = '<script>alert(1)</script>';
        $hacker = User::factory()->create(['name' => $evil]);
        $this->log($app, 'updated', ['name' => $evil, 'areas' => [$evil], 'owner_name' => '<b>x</b>'], ['name' => '"><img src=x onerror=alert(2)>', 'areas' => [$evil], 'owner_name' => $evil], $hacker);
        $this->logComment($app, $evil, $hacker);

        $html = $this->show($app);
        $section = $this->timelineHtml($html);

        $this->assertStringNotContainsString('<script>alert', $section);
        $this->assertStringNotContainsString('<img', $section);
        $this->assertStringNotContainsString('<b>x</b>', $section);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $section);
    }

    public function test_ids_in_the_page_are_unique(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $this->log($app, 'updated', ['progress' => 1], ['progress' => 2]);
        $this->log($app, 'updated', ['progress' => 2], ['progress' => 3]);
        $this->logComment($app, 'Hola');

        $html = $this->show($app);

        preg_match_all('/\sid="([^"]+)"/', $html, $matches);
        $this->assertSame([], array_keys(array_filter(array_count_values($matches[1]), fn ($n) => $n > 1)));
        $this->assertStringContainsString('aria-labelledby="historial-titulo"', $html);
        $this->assertStringContainsString('id="historial-titulo"', $html);
    }

    /**
     * @return array<string, array{UserRole}>
     */
    public static function everyRole(): array
    {
        return TrackerAccessTest::everyRole();
    }

    #[DataProvider('everyRole')]
    public function test_every_role_can_see_the_history(UserRole $role): void
    {
        $this->signInAs($role);
        $app = $this->makeApp();
        $this->log($app, 'updated', ['name' => 'Antes'], ['name' => 'Después']);

        $this->assertStringContainsString('Nombre: Antes → Después', $this->timelineText($this->show($app)));
    }

    public function test_a_user_without_a_known_role_gets_403_and_no_history(): void
    {
        $app = $this->makeApp();
        $this->log($app, 'updated', ['name' => 'Secreto-viejo'], ['name' => 'Secreto-nuevo']);
        $user = User::factory()->create();
        $user->setRawAttributes(array_merge($user->getAttributes(), ['role' => 'nonsense']));
        $this->signIn($user);

        $html = $this->get(route('apps.show', $app))->assertForbidden()->getContent();

        $this->assertStringNotContainsString('Secreto-nuevo', $html);
    }

    public function test_a_guest_is_redirected_to_login(): void
    {
        $app = $this->makeApp();

        $this->get(route('apps.show', $app))->assertRedirect('/login');
    }

    public function test_the_audited_columns_hold_no_secrets(): void
    {
        $columns = array_merge(TrackedApp::AUDITED_COLUMNS, ['body', 'kind', 'comment_id']);

        foreach ($columns as $column) {
            $this->assertDoesNotMatchRegularExpression('/mail|token|password|secret|remember/i', $column);
        }
    }

    public function test_query_count_does_not_grow_with_the_number_of_entries(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $this->show($app); // warm-up: the acting user caches its company

        $fill = function (int $n) use ($app): void {
            foreach (range(1, $n) as $i) {
                $this->log($app, 'updated', ['progress' => $i, 'owner_user_id' => null], ['progress' => $i + 1, 'owner_user_id' => User::factory()->create()->id], User::factory()->create());
                $this->logComment($app, "Comentario $i", User::factory()->create());
            }
        };

        $fill(3);
        $few = $this->queriesFor($app);
        $fill(27);
        $many = $this->queriesFor($app);

        $this->assertSame($few, $many, "Query count grew with the entries ($few vs $many): N+1.");
    }

    private function queriesFor(TrackedApp $app): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('apps.show', $app))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
