<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\TrackedApp;
use App\Support\Audit\AuditTimeline;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\WithoutAuditTriggers;

/**
 * T18: the detail page uses the board's width, puts the corrections and the modules right after the summary
 * (two columns from xl, one column in reading order below it) and folds the history behind a native disclosure,
 * one bounded page at a time.
 */
class TrackerDetailLayoutTest extends TrackerTestCase
{
    use WithoutAuditTriggers;

    private function makeApp(string $code = 'APP-05'): TrackedApp
    {
        $app = TrackedApp::factory()->create(['code' => $code, 'name' => 'Gestor Cartera']);
        $this->withoutAuditTriggers();
        DB::table('audit_log')->delete();

        return $app;
    }

    private function entries(TrackedApp $app, int $count): void
    {
        foreach (range(1, $count) as $n) {
            AuditEntry::factory()->create([
                'auditable_type' => $app->getMorphClass(),
                'auditable_id' => $app->id,
                'app_id' => $app->id,
                'event' => 'updated',
                'old_values' => ['progress' => $n - 1],
                'new_values' => ['progress' => $n],
                'created_at' => '2026-11-04 10:00:00',
            ]);
        }
    }

    private function html(TrackedApp $app, string $query = ''): string
    {
        return $this->get(route('apps.show', $app).$query)->assertOk()->getContent();
    }

    /** Plain text with collapsed whitespace. */
    private function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
    }

    private function history(string $html): string
    {
        $this->assertSame(1, preg_match('/<section id="historial".*?<\/section>/s', $html, $match), 'History section not found.');

        return $match[0];
    }

    public function test_the_page_is_as_wide_as_the_board_and_has_the_two_column_layout(): void
    {
        $this->signInAs(UserRole::Admin);
        $html = $this->html($this->makeApp());

        $this->assertStringContainsString('id="contenido" data-detail class="mx-auto flex w-full max-w-[1440px]', $html);
        $this->assertStringNotContainsString('max-w-[1100px]', $html);
        foreach (['t-detail-layout', 't-detail-resumen', 't-detail-side', 't-detail-rest'] as $class) {
            $this->assertSame(1, substr_count($html, $class), "$class must appear once.");
        }
    }

    public function test_the_dom_order_is_the_reading_order_with_the_working_cards_right_after_the_summary(): void
    {
        $this->signInAs(UserRole::Admin);
        $html = $this->html($this->makeApp());

        $order = [
            'id="resumen-titulo"',
            'id="correcciones"',
            'id="modulos"',
            'id="detalle-titulo"',
            'id="comentarios"',
            'id="historial"',
        ];
        $positions = array_map(fn (string $needle) => strpos($html, $needle), $order);

        $this->assertNotContains(false, $positions, 'A section is missing.');
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'The sections are not in reading order.');
    }

    public function test_the_corrections_sit_in_the_side_column_and_the_modules_open_the_left_column(): void
    {
        $this->signInAs(UserRole::Admin);
        $html = $this->html($this->makeApp());

        $this->assertSame(1, preg_match('/<div class="t-detail-side">(.*?)<div class="t-detail-rest">(.*?)<\/main>/s', $html, $m));
        $this->assertStringContainsString('id="correcciones"', $m[1]);
        $this->assertStringNotContainsString('id="modulos"', $m[1]);
        // The modules come first in the left column, so they are near the top whatever the corrections list holds.
        $this->assertStringContainsString('id="modulos"', $m[2]);
        $this->assertLessThan(strpos($m[2], 'id="detalle-titulo"'), strpos($m[2], 'id="modulos"'));
        $this->assertLessThan(strpos($m[2], 'id="comentarios"'), strpos($m[2], 'id="detalle-titulo"'));
        // The history is a full-width block after the two columns, not inside either.
        $this->assertGreaterThan(strpos($html, 'id="comentarios"'), strpos($html, 'id="historial"'));
        $this->assertMatchesRegularExpression('/<\/section>\s*<\/div>\s*<\/div>\s*<section id="historial"/', $html, 'The history must follow the closed layout.');
    }

    public function test_the_one_column_layout_has_quick_links_to_the_cards_far_down(): void
    {
        $this->signInAs(UserRole::Reader);
        $html = $this->html($this->makeApp());

        $this->assertMatchesRegularExpression('/<nav aria-label="Ir a una sección" class="t-jump lg:hidden">(.*?)<\/nav>/s', $html);
        preg_match('/<nav aria-label="Ir a una sección".*?<\/nav>/s', $html, $nav);
        foreach (['correcciones', 'modulos', 'comentarios', 'historial'] as $id) {
            $this->assertStringContainsString('href="#'.$id.'"', $nav[0]);
            $this->assertStringContainsString('id="'.$id.'"', $html, "The target #$id must exist.");
        }
    }

    public function test_the_summary_facts_use_the_wide_variant_and_the_page_has_no_inline_styles(): void
    {
        $this->signInAs(UserRole::Admin);
        $html = $this->html($this->makeApp());

        $this->assertStringContainsString('t-fold-card__body t-facts t-facts--cols', $html);
        $this->assertStringNotContainsString(' style=', $html);
    }

    public function test_a_short_history_has_no_disclosure_and_no_pager(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->entries($app, AuditTimeline::VISIBLE);

        $history = $this->history($this->html($app));

        $this->assertSame(AuditTimeline::VISIBLE, substr_count($history, 'class="t-event"'));
        $this->assertStringNotContainsString('<details', $history);
        $this->assertStringNotContainsString('cambios anteriores', $history);
        $this->assertStringNotContainsString('t-pager', $history);
    }

    public function test_the_latest_five_are_visible_and_the_rest_is_folded_in_a_native_disclosure(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->entries($app, 23);

        $history = $this->history($this->html($app));

        $this->assertSame(1, substr_count($history, '<details class="t-fold">'));
        $this->assertStringNotContainsString('<details class="t-fold" open', $history);
        $this->assertStringContainsString('Ver los 18 cambios anteriores', $history);
        $this->assertSame(23, substr_count($history, 'class="t-event"'));
        // The first five sit before the disclosure, the other eighteen inside it.
        [$before, $inside] = explode('<details class="t-fold">', $history, 2);
        $this->assertSame(5, substr_count($before, 'class="t-event"'));
        $this->assertSame(18, substr_count($inside, 'class="t-event"'));
        // Newest first: the last entry written (progress 23) is the first one shown.
        $this->assertStringContainsString('Avance: 22% → 23%', $this->text($before));
        $this->assertStringNotContainsString('Avance: 12% → 13%', $this->text($before));
        $this->assertStringContainsString('Avance: 12% → 13%', $this->text($inside));
        // The summary is a real, focusable control of the kit.
        $this->assertMatchesRegularExpression('/<summary class="g-btn[^"]*">Ver los 18 cambios anteriores<\/summary>/', $history);
    }

    public function test_a_long_history_is_paged_and_a_page_holds_at_most_fifty_entries(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->entries($app, 120);

        $first = $this->history($this->html($app));
        $this->assertSame(50, substr_count($first, 'class="t-event"'));
        $this->assertStringContainsString('Página 1 de 3 · 120 cambios, 50 por página.', preg_replace('/\s+/', ' ', strip_tags($first)));
        $this->assertStringNotContainsString('Cambios más recientes', $first);
        $this->assertStringContainsString('historial=2#historial"', $first);

        $second = $this->history($this->html($app, '?historial=2'));
        $this->assertSame(50, substr_count($second, 'class="t-event"'));
        $this->assertStringContainsString('Página 2 de 3', preg_replace('/\s+/', ' ', strip_tags($second)));
        $this->assertStringContainsString('Cambios más recientes', $second);
        $this->assertStringContainsString('Cambios anteriores', $second);
        // The way back to page 1 carries no page parameter.
        $this->assertMatchesRegularExpression('/href="[^"?]*#historial">Cambios más recientes/', $second);

        $third = $this->history($this->html($app, '?historial=3'));
        $this->assertSame(20, substr_count($third, 'class="t-event"'));
        $this->assertStringContainsString('Cambios más recientes', $third);
        $this->assertStringNotContainsString('Cambios anteriores', $third);
    }

    public function test_the_pager_keeps_the_list_filters_and_drops_anything_else(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->entries($app, 60);

        $history = $this->history($this->html($app, '?q=cartera&evil=1'));

        $this->assertStringContainsString('q=cartera', $history);
        $this->assertStringNotContainsString('evil', $history);
    }

    public function test_an_invalid_or_out_of_range_page_falls_back_without_error(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->entries($app, 60);

        foreach (['?historial=abc', '?historial=0', '?historial=-3', '?historial=1.5', '?historial[]=2', '?historial=', '?historial=99999999999999999999'] as $query) {
            $history = $this->history($this->html($app, $query));
            $this->assertStringContainsString('Página 1 de 2', preg_replace('/\s+/', ' ', strip_tags($history)), "Query $query");
            $this->assertSame(50, substr_count($history, 'class="t-event"'), "Query $query");
        }

        // A page past the last one shows the last page, still bounded.
        $history = $this->history($this->html($app, '?historial=999'));
        $this->assertStringContainsString('Página 2 de 2', preg_replace('/\s+/', ' ', strip_tags($history)));
        $this->assertSame(10, substr_count($history, 'class="t-event"'));
    }

    public function test_the_page_number_helper_is_strict(): void
    {
        $this->assertSame(1, AuditTimeline::pageFrom(null));
        $this->assertSame(1, AuditTimeline::pageFrom(['2']));
        $this->assertSame(1, AuditTimeline::pageFrom('0'));
        $this->assertSame(1, AuditTimeline::pageFrom('1001'));
        $this->assertSame(7, AuditTimeline::pageFrom('7'));
        $this->assertSame(1000, AuditTimeline::pageFrom('1000'));
    }

    public function test_an_empty_history_says_so_and_a_reader_sees_the_same_folded_history(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();

        $this->assertStringContainsString('Aún no hay cambios registrados.', $this->history($this->html($app)));

        $this->entries($app, 12);
        $history = $this->history($this->html($app));

        $this->assertStringContainsString('Ver los 7 cambios anteriores', $history);
        $this->assertStringNotContainsString('<form', $history);
    }

    public function test_query_count_does_not_grow_with_the_history(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->entries($app, 3);
        // Warm-up: the first request of a signed-in user loads their company once, whatever the history.
        $this->queries($app);
        $few = $this->queries($app);
        $this->entries($app, 60);
        $many = $this->queries($app);

        $this->assertSame($few, $many, "Query count grew with the history ($few vs $many): N+1.");
    }

    private function queries(TrackedApp $app): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('apps.show', $app))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
