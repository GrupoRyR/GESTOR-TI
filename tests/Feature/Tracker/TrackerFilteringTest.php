<?php

namespace Tests\Feature\Tracker;

use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Models\TrackedApp;
use PHPUnit\Framework\Attributes\DataProvider;

class TrackerFilteringTest extends TrackerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAs();
    }

    /** @param  array<string, mixed>  $attributes */
    private function app(string $code, array $attributes = [], ?int $rank = null, ?PriorityTier $tier = null): TrackedApp
    {
        $app = TrackedApp::factory()->create(array_merge([
            'code' => $code,
            'name' => 'Nombre '.$code,
            'description' => 'Descripcion '.$code,
            'company_scope' => CompanyScope::Sgx,
            'status' => AppStatus::Pendiente,
        ], $attributes));

        if ($rank !== null) {
            $app->forceFill(['priority_rank' => $rank, 'priority_tier' => $tier ?? PriorityTier::Corto])->save();
        }

        return $app;
    }

    // --- sorting -----------------------------------------------------------

    public function test_ranked_apps_come_first_by_rank_and_unranked_last_by_code(): void
    {
        $this->app('Z-9');
        $this->app('A-1');
        $this->app('R-3', rank: 3);
        $this->app('R-1', rank: 1);
        $this->app('R-2', rank: 2);

        $this->assertSame(['R-1', 'R-2', 'R-3', 'A-1', 'Z-9'], $this->codesIn($this->get('/')));
    }

    public function test_board_keeps_the_same_order_inside_each_column(): void
    {
        $this->app('B-2');
        $this->app('B-1');
        $this->app('B-9', rank: 5);

        $this->assertSame(['B-9', 'B-1', 'B-2'], $this->boardColumns($this->get('/?view=board'))['pendiente']);
    }

    // --- search ------------------------------------------------------------

    public function test_search_matches_code_name_and_description(): void
    {
        $this->app('APP-100', ['name' => 'Cartera', 'description' => 'Cobros']);
        $this->app('APP-200', ['name' => 'Inventario', 'description' => 'Bodegas']);
        $this->app('APP-300', ['name' => 'Ventas', 'description' => 'Pedidos de clientes']);

        $this->assertSame(['APP-100'], $this->codesIn($this->get('/?q=app-100')), 'by code');
        $this->assertSame(['APP-200'], $this->codesIn($this->get('/?q=invent')), 'by name');
        $this->assertSame(['APP-300'], $this->codesIn($this->get('/?q=clientes')), 'by description');
    }

    public function test_search_with_a_percent_sign_is_literal_not_a_wildcard(): void
    {
        $this->app('APP-1', ['name' => 'Avance 100% real']);
        $this->app('APP-2', ['name' => 'Otra']);
        $this->app('APP-3', ['name' => 'Tercera']);

        $this->assertSame(['APP-1'], $this->codesIn($this->get('/?q='.urlencode('%'))));
        $this->assertSame([], $this->codesIn($this->get('/?q='.urlencode('%%%'))));
    }

    public function test_search_with_an_underscore_is_literal_not_a_single_char_wildcard(): void
    {
        $this->app('APP-1', ['name' => 'solo_guion']);
        $this->app('APP-2', ['name' => 'soloXguion']);

        $this->assertSame(['APP-1'], $this->codesIn($this->get('/?q=solo_guion')));
    }

    public function test_search_with_backslash_or_the_escape_character_is_literal(): void
    {
        $this->app('APP-1', ['name' => 'Ruta C:\\datos']);
        $this->app('APP-2', ['name' => 'Alerta! critica']);
        $this->app('APP-3', ['name' => 'Otra cosa']);

        $this->assertSame(['APP-1'], $this->codesIn($this->get('/?q='.urlencode('\\datos'))));
        $this->assertSame(['APP-2'], $this->codesIn($this->get('/?q='.urlencode('!'))));
        $this->assertSame([], $this->codesIn($this->get('/?q='.urlencode('!%'))), 'escape char followed by a wildcard');
    }

    public function test_search_ignores_surrounding_whitespace_and_non_string_values(): void
    {
        $this->app('APP-1');
        $this->app('APP-2');

        $this->assertCount(2, $this->codesIn($this->get('/?q=%20%20')), 'blank search = no filter');
        $this->get('/?q[]=x')->assertOk();
        $this->assertCount(2, $this->codesIn($this->get('/?q[]=x')), 'array value is ignored');
    }

    public function test_search_with_invalid_utf8_bytes_is_ignored(): void
    {
        $this->app('APP-1');

        $this->assertSame(['APP-1'], $this->codesIn($this->get('/?q=%FF%FEabc&company=%FF')));
    }

    public function test_search_term_is_echoed_escaped_in_the_field(): void
    {
        $response = $this->get('/?q='.urlencode('"><script>alert(1)</script>'))->assertOk();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $response->getContent());
        $response->assertSee('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    // --- filters -----------------------------------------------------------

    public function test_company_filter(): void
    {
        $this->app('S-1', ['company_scope' => CompanyScope::Sgx]);
        $this->app('D-1', ['company_scope' => CompanyScope::Sdc]);
        $this->app('G-1', ['company_scope' => CompanyScope::Grupo]);
        $this->app('N-1', ['company_scope' => null]);

        $this->assertSame(['D-1'], $this->codesIn($this->get('/?company=sdc')));
        $this->assertSame(['G-1'], $this->codesIn($this->get('/?company=grupo')));
        $this->assertSame(['S-1'], $this->codesIn($this->get('/?company=sgx')));
    }

    public function test_priority_filter_ranked_unranked_and_tier(): void
    {
        $this->app('R-1', rank: 1, tier: PriorityTier::Inmediato);
        $this->app('R-2', rank: 2, tier: PriorityTier::Mediano);
        $this->app('U-1');

        $this->assertSame(['R-1', 'R-2'], $this->codesIn($this->get('/?priority=ranked')));
        $this->assertSame(['U-1'], $this->codesIn($this->get('/?priority=unranked')));
        $this->assertSame(['R-1'], $this->codesIn($this->get('/?priority=inmediato')));
        $this->assertSame(['R-2'], $this->codesIn($this->get('/?priority=mediano')));
        $this->assertSame(['R-1', 'R-2', 'U-1'], $this->codesIn($this->get('/?priority=any')));
    }

    public function test_status_filter(): void
    {
        $this->app('P-1', ['status' => AppStatus::Pendiente]);
        $this->app('T-1', ['status' => AppStatus::EnPruebas]);
        $this->app('X-1', ['status' => AppStatus::Produccion]);

        $this->assertSame(['T-1'], $this->codesIn($this->get('/?status=en_pruebas')));
        $this->assertSame(['X-1'], $this->codesIn($this->get('/?status=produccion')));
    }

    public function test_filters_combine_with_and(): void
    {
        $this->app('A-1', ['company_scope' => CompanyScope::Sgx, 'status' => AppStatus::Produccion, 'name' => 'Cartera'], rank: 1);
        $this->app('A-2', ['company_scope' => CompanyScope::Sgx, 'status' => AppStatus::Produccion, 'name' => 'Cartera']);
        $this->app('A-3', ['company_scope' => CompanyScope::Sdc, 'status' => AppStatus::Produccion, 'name' => 'Cartera'], rank: 2);
        $this->app('A-4', ['company_scope' => CompanyScope::Sgx, 'status' => AppStatus::Pendiente, 'name' => 'Cartera'], rank: 3);
        $this->app('A-5', ['company_scope' => CompanyScope::Sgx, 'status' => AppStatus::Produccion, 'name' => 'Otra'], rank: 4);

        $this->assertSame(
            ['A-1'],
            $this->codesIn($this->get('/?q=cartera&company=sgx&status=produccion&priority=ranked')),
        );
        $this->assertSame(
            ['A-1', 'A-2'],
            $this->codesIn($this->get('/?q=cartera&company=sgx&status=produccion')),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownQueries(): array
    {
        return [
            'company' => ['company=marte'],
            'priority' => ['priority=urgentisimo'],
            'status' => ['status=hecho'],
            'view' => ['view=carrusel'],
            'array values' => ['company[]=sgx&priority[x]=ranked&status[]=pendiente&view[]=board'],
            'empty values' => ['company=&priority=&status=&view=&q='],
            'case mismatch' => ['company=SGX&status=Pendiente'],
        ];
    }

    #[DataProvider('unknownQueries')]
    public function test_unknown_filter_values_are_ignored_and_never_error(string $query): void
    {
        $this->app('A-1', ['company_scope' => CompanyScope::Sgx, 'status' => AppStatus::Pendiente]);
        $this->app('A-2', ['company_scope' => CompanyScope::Sdc, 'status' => AppStatus::Produccion]);

        $response = $this->get('/?'.$query)->assertOk();

        $this->assertSame(['A-1', 'A-2'], $this->codesIn($response));
        $response->assertDontSee('Limpiar filtros');
    }

    public function test_active_filters_show_as_chips_with_a_clear_link(): void
    {
        $this->app('A-1', ['company_scope' => CompanyScope::Sgx]);

        $response = $this->get('/?company=sgx&status=en_pruebas&priority=unranked&q=hola')->assertOk();

        $response->assertSee('Búsqueda: «hola»', false)
            ->assertSee('Empresa: SGX')
            ->assertSee('Estado: En pruebas')
            ->assertSee('Prioridad: Sin priorizar')
            ->assertSee('Limpiar filtros');
    }

    public function test_each_chip_clears_only_its_own_filter(): void
    {
        $response = $this->get('/?company=sgx&status=en_pruebas')->assertOk();
        $html = $response->getContent();

        // Chip of company links to the page that keeps status only, and vice versa.
        $this->assertMatchesRegularExpression('/href="[^"]*\?status=en_pruebas"[^>]*>\s*<span aria-hidden="true">×<\/span>\s*<span class="sr-only">Quitar filtro Empresa: SGX/', $html);
        $this->assertMatchesRegularExpression('/href="[^"]*\?company=sgx"[^>]*>\s*<span aria-hidden="true">×<\/span>\s*<span class="sr-only">Quitar filtro Estado: En pruebas/', $html);
    }

    public function test_filters_survive_in_the_view_switch_links(): void
    {
        $html = $this->get('/?q=hola%20mundo&company=sgx&priority=ranked&status=en_pruebas')->assertOk()->getContent();

        foreach (['Lista' => false, 'Tablero' => true] as $label => $board) {
            $this->assertSame(1, preg_match('/<a href="([^"]*)"[^>]*>\s*'.$label.'\s*</', $html, $match), "link $label");
            parse_str((string) parse_url(html_entity_decode($match[1]), PHP_URL_QUERY), $query);

            $expected = ['q' => 'hola mundo', 'company' => 'sgx', 'priority' => 'ranked', 'status' => 'en_pruebas'];
            if ($board) {
                $expected['view'] = 'board';
            }
            $this->assertEquals($expected, $query, "query of the $label link");
        }
    }

    public function test_filter_chips_can_shrink_and_wrap_a_long_unbroken_term(): void
    {
        $html = $this->get('/?q='.str_repeat('x', 100))->assertOk()->getContent();
        $this->assertStringContainsString('<span class="t-chip-label">', $html);

        $css = file_get_contents(resource_path('css/tracker.css'));
        $this->assertMatchesRegularExpression('/\.t-chips\s*>\s*li\s*\{[^}]*max-width:\s*100%;[^}]*min-width:\s*0;/s', $css);
        $this->assertMatchesRegularExpression('/\.t-chip-label\s*\{[^}]*min-width:\s*0;[^}]*overflow-wrap:\s*anywhere;|\.t-chip-label\s*\{[^}]*overflow-wrap:\s*anywhere;[^}]*min-width:\s*0;/s', $css);
    }

    public function test_board_view_is_kept_when_filters_are_cleared(): void
    {
        $html = $this->get('/?view=board&company=sgx')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/href="[^"]*\?view=board"[^>]*>\s*Limpiar filtros/', $html);
        $this->assertStringContainsString('<input type="hidden" name="view" value="board">', $html);
    }

    public function test_filter_form_is_a_labelled_get_form(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<form[^>]*method="GET"[^>]*role="search"|<form[^>]*role="search"[^>]*method="GET"/', $html);
        foreach (['buscar' => 'q', 'filtro-empresa' => 'company', 'filtro-prioridad' => 'priority', 'filtro-estado' => 'status'] as $id => $name) {
            $this->assertStringContainsString('<label for="'.$id.'"', $html, "label for $id");
            $this->assertMatchesRegularExpression('/<(input|select)[^>]*id="'.$id.'"[^>]*name="'.$name.'"/', $html, "control $id");
        }
        $this->assertStringNotContainsString('name="_token"', substr($html, strpos($html, 'role="search"'), 3000), 'a GET search form needs no CSRF token');
    }

    public function test_selected_filters_are_marked_selected_in_the_form(): void
    {
        $html = $this->get('/?company=sdc&status=produccion&priority=corto')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<option value="sdc"\s+selected/', $html);
        $this->assertMatchesRegularExpression('/<option value="produccion"\s+selected/', $html);
        $this->assertMatchesRegularExpression('/<option value="corto"\s+selected/', $html);
    }

    public function test_the_search_is_always_visible_and_the_other_filters_live_in_a_closed_disclosure(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $search = strpos($html, 'id="buscar"');
        $button = strpos($html, '>Buscar</button>');
        $fold = strpos($html, '<details class="t-filters-fold"');
        $foldEnd = strpos($html, '</details>', $fold);
        $this->assertNotFalse($fold);
        $this->assertLessThan($fold, $search);
        $this->assertLessThan($fold, $button);
        foreach (['filtro-empresa', 'filtro-prioridad', 'filtro-estado'] as $id) {
            $position = strpos($html, 'id="'.$id.'"');
            $this->assertGreaterThan($fold, $position, $id);
            $this->assertLessThan($foldEnd, $position, $id);
        }
        $this->assertStringNotContainsString('<details class="t-filters-fold" open', $html);
        $this->assertMatchesRegularExpression('#<summary[^>]*>\s*Filtros#', $html);
        $apply = strpos($html, '>Aplicar</button>');
        $this->assertGreaterThan($fold, $apply);
        $this->assertLessThan($foldEnd, $apply);
    }

    public function test_the_filters_badge_counts_only_the_filters_inside_the_disclosure(): void
    {
        $this->app('A-1');

        $this->assertStringNotContainsString('t-badge', $this->get('/')->assertOk()->getContent());
        $this->assertStringNotContainsString('t-badge', $this->get('/?q=hola&view=board')->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#<span class="t-badge">\s*1\s*<span class="sr-only"> aplicado</span>#', $this->get('/?company=sgx')->getContent());
        $this->assertMatchesRegularExpression('#<span class="t-badge">\s*3\s*<span class="sr-only"> aplicados</span>#', $this->get('/?company=sgx&status=produccion&priority=corto&q=hola')->getContent());
        // Unknown values are ignored, so they never count.
        $this->assertStringNotContainsString('t-badge', $this->get('/?company=zzz&status=zzz&priority=zzz')->getContent());
    }

    public function test_applied_filters_stay_visible_as_chips_outside_the_closed_disclosure(): void
    {
        $html = $this->get('/?company=sgx&status=en_pruebas&q=hola')->assertOk()->getContent();

        $foldEnd = strpos($html, '</details>', strpos($html, '<details class="t-filters-fold"'));
        $chips = strpos($html, 'aria-label="Filtros activos"');
        $this->assertNotFalse($chips);
        $this->assertGreaterThan($foldEnd, $chips);
        $this->assertStringContainsString('Búsqueda: «hola»', substr($html, $chips, 1200));
    }
}
