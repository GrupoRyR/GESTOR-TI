<?php

namespace Tests\Feature\Tracker;

use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Enums\UserRole;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class TrackerRenderingTest extends TrackerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAs();
    }

    // --- list view ---------------------------------------------------------

    public function test_list_is_the_default_view_and_shows_the_fields_of_each_app(): void
    {
        $owner = User::factory()->create(['name' => 'Marta Gomez']);
        $app = TrackedApp::factory()->create([
            'code' => 'APP-77',
            'name' => 'Toma de pedidos',
            'company_scope' => CompanyScope::Sdc,
            'origin' => AppOrigin::Claude,
            'status' => AppStatus::EnPruebas,
            'progress' => 64,
        ]);
        $app->forceFill(['owner_user_id' => $owner->id, 'priority_rank' => 4, 'priority_tier' => PriorityTier::Corto])->save();

        $response = $this->get('/')->assertOk();

        $response->assertSee('data-view="list"', false)
            ->assertDontSee('data-column=', false)
            ->assertSee('APP-77')
            ->assertSee('Toma de pedidos')
            ->assertSee('SDC')
            ->assertDontSee('Origen:')
            ->assertSee('En pruebas')
            ->assertSee('64%')
            ->assertSee('#4')
            ->assertSee('Corto plazo')
            ->assertSee('Marta Gomez');
        $this->assertMatchesRegularExpression('/class="g-bar"[^>]*role="progressbar"[^>]*aria-valuenow="64"/', $response->getContent());
        $this->assertStringContainsString('<i class="w-[64%]"></i>', $response->getContent());
    }

    public function test_unranked_app_shows_sin_priorizar_and_text_owner_is_the_fallback(): void
    {
        TrackedApp::factory()->create(['owner_name' => 'Equipo Cartera']);

        $this->get('/')->assertOk()
            ->assertSee('Sin priorizar')
            ->assertSee('Equipo Cartera');
    }

    public function test_progress_bar_is_clamped_to_the_0_100_range(): void
    {
        TrackedApp::factory()->create(['code' => 'OVER', 'progress' => 250]);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<i class="w-[100%]"></i>', $html);
        $this->assertStringContainsString('aria-valuenow="100"', $html);
        $this->assertStringNotContainsString('w-[250%]', $html);
        $this->assertStringNotContainsString('aria-valuenow="250"', $html);
    }

    public function test_rows_link_to_the_detail_page_by_code(): void
    {
        $this->assertTrue(Route::has('apps.show'));

        $app = TrackedApp::factory()->create(['code' => 'APP-1', 'name' => 'Cartera']);

        $this->get('/')->assertOk()->assertSee('href="'.route('apps.show', $app).'"', false);
    }

    // --- duplicate flag ----------------------------------------------------

    public function test_duplicate_flag_appears_only_on_overlapped_apps(): void
    {
        $a = TrackedApp::factory()->create(['code' => 'APP-05']);
        $b = TrackedApp::factory()->create(['code' => 'CLD-02']);
        TrackedApp::factory()->create(['code' => 'APP-99']);
        $a->markOverlap($b);

        $response = $this->get('/')->assertOk();

        $this->assertSame(2, substr_count($response->getContent(), 'Posible duplicado'));
        $this->assertSame(['APP-05', 'APP-99', 'CLD-02'], $this->codesIn($response));
        // Each flagged app names the other one for screen readers and sighted users alike.
        $response->assertSee('Se solapa con CLD-02')->assertSee('Se solapa con APP-05');
    }

    public function test_manual_duplicate_mark_from_the_inventory_also_shows_the_flag(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-08', 'possible_duplicate' => true]);
        TrackedApp::factory()->create(['code' => 'APP-09']);

        $response = $this->get('/')->assertOk();

        $this->assertSame(1, substr_count($response->getContent(), 'Posible duplicado'));
    }

    public function test_no_flag_when_nothing_overlaps(): void
    {
        TrackedApp::factory()->count(3)->create();

        $this->get('/')->assertOk()->assertDontSee('Posible duplicado');
    }

    // --- board view --------------------------------------------------------

    public function test_board_groups_apps_in_four_status_columns(): void
    {
        TrackedApp::factory()->create(['code' => 'P-1', 'status' => AppStatus::Pendiente]);
        TrackedApp::factory()->create(['code' => 'D-1', 'status' => AppStatus::EnDesarrollo]);
        TrackedApp::factory()->create(['code' => 'D-2', 'status' => AppStatus::EnDesarrollo]);
        TrackedApp::factory()->create(['code' => 'T-1', 'status' => AppStatus::EnPruebas]);
        TrackedApp::factory()->create(['code' => 'X-1', 'status' => AppStatus::Produccion]);

        $response = $this->get('/?view=board')->assertOk();

        $this->assertSame([
            'pendiente' => ['P-1'],
            'en_desarrollo' => ['D-1', 'D-2'],
            'en_pruebas' => ['T-1'],
            'produccion' => ['X-1'],
        ], $this->boardColumns($response));
        $response->assertSee('data-view="board"', false)
            ->assertSeeInOrder(['Pendiente', 'En desarrollo', 'En pruebas', 'Producción']);
    }

    public function test_board_applies_the_same_filters(): void
    {
        TrackedApp::factory()->create(['code' => 'P-1', 'status' => AppStatus::Pendiente, 'company_scope' => CompanyScope::Sgx]);
        TrackedApp::factory()->create(['code' => 'P-2', 'status' => AppStatus::Pendiente, 'company_scope' => CompanyScope::Sdc]);
        TrackedApp::factory()->create(['code' => 'X-1', 'status' => AppStatus::Produccion, 'company_scope' => CompanyScope::Sdc]);

        $columns = $this->boardColumns($this->get('/?view=board&company=sdc'));

        $this->assertSame(['P-2'], $columns['pendiente']);
        $this->assertSame(['X-1'], $columns['produccion']);
        $this->assertSame([], $columns['en_pruebas']);
    }

    public function test_empty_board_columns_say_so_and_cards_show_the_flag_too(): void
    {
        $a = TrackedApp::factory()->create(['code' => 'P-1', 'status' => AppStatus::Pendiente]);
        $a->markOverlap(TrackedApp::factory()->create(['code' => 'P-2', 'status' => AppStatus::Pendiente]));

        $response = $this->get('/?view=board')->assertOk();

        $response->assertSee('Sin aplicaciones');
        $this->assertSame(2, substr_count($response->getContent(), 'Posible duplicado'));
    }

    public function test_view_switch_is_made_of_links_with_aria_current(): void
    {
        $list = $this->get('/')->getContent();
        $board = $this->get('/?view=board')->getContent();

        $this->assertMatchesRegularExpression('/<a [^>]*aria-current="page"[^>]*>\s*Lista\s*</', $list);
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*aria-current="page"[^>]*>\s*Tablero\s*</', $list);
        $this->assertMatchesRegularExpression('/<a [^>]*aria-current="page"[^>]*>\s*Tablero\s*</', $board);
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*aria-current="page"[^>]*>\s*Lista\s*</', $board);
    }

    // --- empty states ------------------------------------------------------

    public function test_empty_portfolio_has_its_own_message_and_no_clear_link(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('Aún no hay aplicaciones registradas')
            ->assertDontSee('Limpiar filtros')
            ->assertDontSee('Ninguna aplicación coincide');
    }

    public function test_empty_portfolio_offers_its_next_step_only_to_who_can_create(): void
    {
        $this->get('/')->assertOk()->assertDontSee('Registrar la primera aplicación');

        $this->signInAs(UserRole::Admin);

        $this->assertMatchesRegularExpression(
            '/href="'.preg_quote(route('apps.create'), '/').'" class="g-btn mt-3">Registrar la primera aplicación</',
            $this->get('/')->assertOk()->getContent(),
        );
    }

    public function test_no_result_for_the_filters_offers_to_clear_them(): void
    {
        TrackedApp::factory()->create(['name' => 'Cartera']);

        $response = $this->get('/?q=zzzz')->assertOk();

        $response->assertSee('Ninguna aplicación coincide con los filtros')
            ->assertSee('Limpiar filtros')
            ->assertDontSee('Aún no hay aplicaciones registradas');
        $this->assertMatchesRegularExpression('/href="'.preg_quote(url('/'), '/').'"[^>]*>\s*Limpiar filtros/', $response->getContent());
    }

    public function test_result_count_mentions_shown_and_total(): void
    {
        TrackedApp::factory()->count(3)->create(['name' => 'Alfa']);
        TrackedApp::factory()->count(2)->create(['name' => 'Beta']);

        $this->get('/?q=alfa')->assertOk()->assertSee('Mostrando 3 de 5 aplicaciones');
        $this->get('/')->assertSee('Mostrando 5 de 5 aplicaciones');
    }

    // --- rows the enums do not know ------------------------------------------

    /** @param  array<string, mixed>  $values */
    private function insertRawApp(string $code, array $values = []): void
    {
        DB::table('apps')->insert(array_merge([
            'code' => $code,
            'name' => 'Fila '.$code,
            'origin' => 'ti',
            'status' => 'pendiente',
            'progress' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ], $values));
    }

    public function test_list_renders_rows_whose_enum_columns_hold_unknown_values(): void
    {
        $this->insertRawApp('OLD-1', [
            'status' => 'archivada',
            'origin' => 'externo',
            'company_scope' => 'otra',
            'priority_rank' => 9,
            'priority_tier' => 'urgente<b>',
        ]);
        TrackedApp::factory()->create(['code' => 'OK-1', 'status' => AppStatus::Pendiente]);

        $response = $this->get('/')->assertOk();

        $this->assertEqualsCanonicalizing(['OLD-1', 'OK-1'], $this->codesIn($response));
        $response->assertSee('archivada')->assertSee('otra')->assertSee('#9')
            ->assertSee('urgente&lt;b&gt;', false);
        $this->assertStringNotContainsString('urgente<b>', $response->getContent());
    }

    public function test_board_puts_an_unknown_status_in_its_own_otro_column(): void
    {
        $this->insertRawApp('OLD-1', ['status' => 'archivada']);
        TrackedApp::factory()->create(['code' => 'OK-1', 'status' => AppStatus::Produccion]);

        $response = $this->get('/?view=board')->assertOk();

        $columns = $this->boardColumns($response);
        $this->assertSame(['pendiente', 'en_desarrollo', 'en_pruebas', 'produccion', 'otro'], array_keys($columns));
        $this->assertSame(['OLD-1'], $columns['otro']);
        $this->assertSame(['OK-1'], $columns['produccion']);
        $response->assertSee('archivada');
    }

    public function test_board_has_no_otro_column_when_every_status_is_known(): void
    {
        TrackedApp::factory()->create();

        $this->assertArrayNotHasKey('otro', $this->boardColumns($this->get('/?view=board')));
    }

    public function test_status_filter_and_stats_survive_unknown_rows(): void
    {
        $this->insertRawApp('OLD-1', ['status' => 'archivada']);
        TrackedApp::factory()->create(['code' => 'OK-1', 'status' => AppStatus::Pendiente]);

        $response = $this->get('/?status=pendiente')->assertOk();

        $this->assertSame(['OK-1'], $this->codesIn($response));
        $response->assertSee('Mostrando 1 de 2 aplicaciones');
    }

    public function test_cards_do_not_repeat_the_origin_but_the_detail_keeps_it(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'ORG-1']);

        foreach (['/', '/?view=board'] as $url) {
            $this->get($url)->assertOk()->assertSee('ORG-1')->assertDontSee('Origen:');
        }

        $this->get('/apps/ORG-1')->assertOk()->assertSee('Origen')->assertSee($app->originLabel());

        // An origin that is not in the enum is still shown, escaped, on the detail page.
        $this->insertRawApp('OLD-1', ['origin' => 'externo']);
        $this->get('/apps/OLD-1')->assertOk()->assertSee('externo');
    }

    // --- safe output -------------------------------------------------------

    public function test_stored_markup_is_escaped_everywhere(): void
    {
        $evil = '<script>alert(1)</script>';
        $owner = User::factory()->create(['name' => '<img src=x onerror=alert(2)>']);
        $a = TrackedApp::factory()->create(['code' => 'X-1', 'name' => $evil, 'description' => $evil, 'owner_name' => $evil]);
        $a->forceFill(['owner_user_id' => $owner->id])->save();
        $a->markOverlap(TrackedApp::factory()->create(['code' => '<b>CODE</b>', 'name' => $evil]));

        foreach (['/', '/?view=board', '/?q=script'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            $this->assertStringNotContainsString('<script>alert(1)</script>', $html, $url);
            $this->assertStringNotContainsString('<img src=x', $html, $url);
            $this->assertStringNotContainsString('<b>CODE</b>', $html, $url);
        }
        $this->get('/')->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }
}
