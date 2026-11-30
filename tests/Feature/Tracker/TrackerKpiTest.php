<?php

namespace Tests\Feature\Tracker;

use App\Enums\AppStatus;
use App\Models\TrackedApp;
use App\Support\TrackerStats;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

class TrackerKpiTest extends TrackerTestCase
{
    /**
     * 7 apps: produccion x2, en_pruebas, en_desarrollo x2, pendiente x2.
     * Progress 100, 80, 60, 40, 25, 20, 0 -> 325 / 7 = 46.4 -> 46.
     * Three of them are ranked, so four are unprioritized.
     */
    private function portfolio(): void
    {
        $rows = [
            [AppStatus::Produccion, 100, 1],
            [AppStatus::Produccion, 80, null],
            [AppStatus::EnPruebas, 60, 2],
            [AppStatus::EnDesarrollo, 40, null],
            [AppStatus::EnDesarrollo, 25, 3],
            [AppStatus::Pendiente, 20, null],
            [AppStatus::Pendiente, 0, null],
        ];
        foreach ($rows as [$status, $progress, $rank]) {
            $app = TrackedApp::factory()->create(['status' => $status, 'progress' => $progress]);
            if ($rank !== null) {
                $app->forceFill(['priority_rank' => $rank])->save();
            }
        }
    }

    /**
     * The link of one indicator tile: the query it applies and whether it is the current filter.
     *
     * @return array{query: array<string, string>, current: bool}
     */
    private function tile(TestResponse $response, string $key): array
    {
        $this->assertSame(
            1,
            preg_match('/<a href="([^"]*)" class="g-tile t-kpi" data-kpi="'.preg_quote($key, '/').'"([^>]*)>/', $response->getContent(), $match),
            "KPI tile [$key] is not a link.",
        );
        parse_str((string) parse_url(html_entity_decode($match[1]), PHP_URL_QUERY), $query);

        return ['query' => $query, 'current' => str_contains($match[2], 'aria-current="true"')];
    }

    public function test_kpi_numbers_on_a_known_fixture(): void
    {
        $this->signInAs();
        $this->portfolio();

        $response = $this->get('/')->assertOk();

        $this->assertSame('2', $this->kpi($response, 'pending'));
        $this->assertSame('2', $this->kpi($response, 'development'));
        $this->assertSame('2', $this->kpi($response, 'production'));
        $this->assertSame('4', $this->kpi($response, 'unprioritized'));
        // The total and the average progress moved into the count line.
        $response->assertSee('Mostrando 7 de 7 aplicaciones · Avance promedio 46%');
    }

    public function test_only_the_four_actionable_tiles_remain_and_they_are_in_spanish(): void
    {
        $this->signInAs();

        $response = $this->get('/')->assertSeeInOrder(['Pendientes', 'En desarrollo', 'En producción', 'Sin priorizar']);

        $this->assertSame(4, substr_count($response->getContent(), 'data-kpi="'));
        foreach (['Total', 'Activas', 'En construcción'] as $gone) {
            $response->assertDontSee('>'.$gone.'<', false);
        }
        $response->assertDontSee('>Avance promedio<', false);
    }

    public function test_each_tile_is_a_link_that_applies_its_filter_and_keeps_the_rest(): void
    {
        $this->signInAs();
        $this->portfolio();

        $response = $this->get('/?q=hola&company=sgx&view=board')->assertOk();

        $keep = ['q' => 'hola', 'company' => 'sgx', 'view' => 'board'];
        $this->assertEquals([...$keep, 'status' => 'pendiente'], $this->tile($response, 'pending')['query']);
        $this->assertEquals([...$keep, 'status' => 'en_desarrollo'], $this->tile($response, 'development')['query']);
        $this->assertEquals([...$keep, 'status' => 'produccion'], $this->tile($response, 'production')['query']);
        $this->assertEquals([...$keep, 'priority' => 'unranked'], $this->tile($response, 'unprioritized')['query']);
        foreach (['pending', 'development', 'production', 'unprioritized'] as $key) {
            $this->assertFalse($this->tile($response, $key)['current'], $key);
        }
    }

    public function test_a_status_tile_replaces_the_current_status_and_keeps_the_priority(): void
    {
        $this->signInAs();

        $response = $this->get('/?status=pendiente&priority=corto')->assertOk();

        $this->assertEquals(['priority' => 'corto', 'status' => 'en_desarrollo'], $this->tile($response, 'development')['query']);
        $this->assertEquals(['priority' => 'unranked', 'status' => 'pendiente'], $this->tile($response, 'unprioritized')['query']);
    }

    public function test_the_tile_of_the_active_filter_is_current_and_pressing_it_clears_that_filter(): void
    {
        $this->signInAs();
        $this->portfolio();

        $response = $this->get('/?status=en_desarrollo&company=sgx')->assertOk();
        $tile = $this->tile($response, 'development');
        $this->assertTrue($tile['current']);
        $this->assertEquals(['company' => 'sgx'], $tile['query']);
        $this->assertFalse($this->tile($response, 'pending')['current']);
        $this->assertFalse($this->tile($response, 'unprioritized')['current']);

        $response = $this->get('/?priority=unranked&status=produccion')->assertOk();
        $tile = $this->tile($response, 'unprioritized');
        $this->assertTrue($tile['current']);
        $this->assertEquals(['status' => 'produccion'], $tile['query']);
        $this->assertTrue($this->tile($response, 'production')['current']);

        // A priority that is not "unranked" does not light the tile.
        $this->assertFalse($this->tile($this->get('/?priority=ranked')->assertOk(), 'unprioritized')['current']);
    }

    public function test_tiles_have_a_visible_state_for_screen_readers_and_a_unique_name_each(): void
    {
        $this->signInAs();

        $html = $this->get('/?status=pendiente')->assertOk()->getContent();

        preg_match_all('#<a href="[^"]*" class="g-tile t-kpi" data-kpi="[a-z]+"[^>]*>(.*?)</a>#s', $html, $tiles);
        $this->assertCount(4, $tiles[1]);
        $this->assertStringContainsString('filtro aplicado', $tiles[1][0]);
        $this->assertStringContainsString('class="sr-only"', $tiles[1][1]);
        $this->assertStringNotContainsString('filtro aplicado', $tiles[1][1]);
    }

    public function test_kpis_cover_the_whole_portfolio_not_the_filtered_result(): void
    {
        $this->signInAs();
        $this->portfolio();

        $response = $this->get('/?status=pendiente&q=no-such-thing')->assertOk();

        $this->assertSame('2', $this->kpi($response, 'pending'));
        $this->assertSame('2', $this->kpi($response, 'production'));
        $this->assertSame('4', $this->kpi($response, 'unprioritized'));
        $response->assertSee('Mostrando 0 de 7 aplicaciones · Avance promedio 46%');
    }

    public function test_empty_portfolio_shows_zeros_and_no_count_line(): void
    {
        $this->signInAs();

        $response = $this->get('/')->assertOk();

        foreach (['pending', 'development', 'production', 'unprioritized'] as $key) {
            $this->assertSame('0', $this->kpi($response, $key), $key);
        }
        $response->assertDontSee('Mostrando')->assertDontSee('Avance promedio');
    }

    public function test_stats_class_computes_everything_in_one_query(): void
    {
        $this->portfolio();

        DB::enableQueryLog();
        $stats = TrackerStats::forPortfolio();
        $queries = DB::getQueryLog();

        $this->assertCount(1, $queries);
        $this->assertSame(
            [7, 2, 2, 2, 46, 4],
            [$stats->total, $stats->pending, $stats->development, $stats->production, $stats->averageProgress, $stats->unprioritized],
        );
    }

    public function test_development_counts_only_en_desarrollo_like_the_filter_it_applies(): void
    {
        $this->signInAs();
        TrackedApp::factory()->create(['status' => AppStatus::EnDesarrollo]);
        TrackedApp::factory()->create(['status' => AppStatus::EnPruebas]);

        $this->assertSame(1, TrackerStats::forPortfolio()->development);
        $this->assertCount(1, $this->codesIn($this->get('/?status=en_desarrollo')));
    }

    public function test_average_progress_clamps_out_of_range_values_like_the_rows_do(): void
    {
        TrackedApp::factory()->create(['progress' => 250]);
        TrackedApp::factory()->create(['progress' => 0]);

        $this->assertSame(50, TrackerStats::forPortfolio()->averageProgress);

        $this->signInAs();
        $this->get('/')->assertSee('Avance promedio 50%');
    }

    public function test_average_progress_rounds_to_the_nearest_integer(): void
    {
        foreach ([10, 11] as $progress) {
            TrackedApp::factory()->create(['progress' => $progress]);
        }

        $this->assertSame(11, TrackerStats::forPortfolio()->averageProgress); // 10.5 rounds up
    }
}
