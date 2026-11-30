<?php

namespace Tests\Feature\Tracker;

use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Enums\UserRole;
use App\Models\Comment;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class TrackerDetailTest extends TrackerTestCase
{
    /** @param  array<string, mixed>  $attributes */
    private function fullApp(array $attributes = []): TrackedApp
    {
        $owner = User::factory()->create(['name' => 'Marta Gomez']);
        $app = TrackedApp::factory()->create(array_merge([
            'code' => 'APP-05',
            'name' => 'Gestor Cartera',
            'company_scope' => CompanyScope::Sdc,
            'origin' => AppOrigin::Claude,
            'status' => AppStatus::EnPruebas,
            'progress' => 64,
            'target_date' => '2027-03-15',
            'areas' => ['Cartera', 'Cobranza'],
            'description' => "Primera linea\nSegunda linea",
            'next_step' => 'Validar con contabilidad',
            'expected_impact' => 'Menos mora',
            'risk_governance' => 'Datos sensibles',
        ], $attributes));
        $app->forceFill(['owner_user_id' => $owner->id, 'priority_rank' => 4, 'priority_tier' => PriorityTier::Corto])->save();
        Correction::factory()->for($app, 'app')->create(['description' => 'Ajustar el reporte']);

        return $app;
    }

    // --- routing and access -----------------------------------------------

    public function test_route_is_named_and_bound_by_the_app_code(): void
    {
        $app = $this->fullApp();

        $this->assertSame('/apps/APP-05', route('apps.show', $app, absolute: false));
        $this->assertSame('code', $app->getRouteKeyName());
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $app = $this->fullApp();

        $this->get(route('apps.show', $app))->assertRedirect('/login');
    }

    /**
     * @return array<string, array{UserRole}>
     */
    public static function everyRole(): array
    {
        return TrackerAccessTest::everyRole();
    }

    #[DataProvider('everyRole')]
    public function test_every_role_can_view_the_detail(UserRole $role): void
    {
        $this->signInAs($role);
        $app = $this->fullApp();

        $this->get(route('apps.show', $app))->assertOk()->assertSee('Gestor Cartera');
    }

    public function test_user_with_an_invalid_role_gets_the_spanish_403_page(): void
    {
        $app = $this->fullApp();
        $user = User::factory()->create();
        $user->setRawAttributes(array_merge($user->getAttributes(), ['role' => 'nonsense']));
        $this->signIn($user);

        $html = $this->get(route('apps.show', $app))->assertForbidden()->getContent();

        $this->assertStringContainsString('Acceso denegado', $html);
        $this->assertStringNotContainsString('Gestor Cartera', $html);
    }

    public function test_unknown_code_is_a_spanish_404_page(): void
    {
        $this->signInAs();

        $html = $this->get('/apps/NOPE-99')->assertNotFound()->getContent();

        $this->assertStringContainsString('<html lang="es"', $html);
        $this->assertStringContainsString('Página no encontrada', $html);
        $this->assertStringNotContainsString('Not Found', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    public function test_404_page_renders_for_a_guest_too(): void
    {
        $html = $this->get('/no-such-page')->assertNotFound()->getContent();

        $this->assertStringContainsString('Página no encontrada', $html);
        $this->assertStringContainsString('data-brand="neutral"', $html);
    }

    // --- content -----------------------------------------------------------

    public function test_every_field_of_the_app_is_shown(): void
    {
        $this->signInAs();
        $app = $this->fullApp();
        $other = TrackedApp::factory()->create(['code' => 'CLD-02', 'name' => 'Cartera Claude']);
        $app->markOverlap($other);

        $response = $this->get(route('apps.show', $app))->assertOk();

        $response->assertSeeInOrder(['APP-05', 'Gestor Cartera'])
            ->assertSee('SDC')
            ->assertSee('Origen')
            ->assertSee('Claude')
            ->assertSee('En pruebas')
            ->assertSee('64%')
            ->assertSee('#4')
            ->assertSee('Corto plazo')
            ->assertSee('Marta Gomez')
            ->assertSee('15/03/2027')
            ->assertSee('Cartera')
            ->assertSee('Cobranza')
            ->assertSee("Primera linea\nSegunda linea")
            ->assertSee('Validar con contabilidad')
            ->assertSee('Ajustar el reporte')
            ->assertSee('Menos mora')
            ->assertSee('Datos sensibles')
            ->assertSee('Posible duplicado')
            ->assertSee('CLD-02')
            ->assertSee('Cartera Claude');
        $this->assertMatchesRegularExpression('/role="progressbar"[^>]*aria-valuenow="64"/', $response->getContent());
        $this->assertStringContainsString('<i class="w-[64%]"></i>', $response->getContent());
    }

    public function test_empty_fields_say_sin_informacion(): void
    {
        $this->signInAs();
        $app = TrackedApp::factory()->create([
            'company_scope' => null, 'owner_name' => null, 'target_date' => null, 'areas' => null,
            'description' => null, 'next_step' => null,
            'expected_impact' => null, 'risk_governance' => null,
        ]);

        $response = $this->get(route('apps.show', $app))->assertOk();

        // Empresa, Responsable, Fecha objetivo, Áreas and the four text fields (corrections have their own section).
        $this->assertSame(8, substr_count($response->getContent(), 'Sin información'));
        $response->assertSee('Sin priorizar')->assertDontSee('Posible duplicado');
    }

    public function test_rows_with_unknown_enum_values_still_render(): void
    {
        $this->signInAs();
        DB::table('apps')->insert([
            'code' => 'OLD-1', 'name' => 'Vieja', 'origin' => 'externo', 'status' => 'archivada',
            'company_scope' => 'otra', 'priority_rank' => 3, 'priority_tier' => 'urgente',
            'progress' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->get('/apps/OLD-1')->assertOk()
            ->assertSee('archivada')->assertSee('externo')->assertSee('otra')->assertSee('urgente');
    }

    public function test_overlaps_link_to_the_other_apps(): void
    {
        $this->signInAs();
        $app = $this->fullApp();
        $other = TrackedApp::factory()->create(['code' => 'CLD-02', 'name' => 'Cartera Claude']);
        $app->markOverlap($other);

        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<a href="'.preg_quote(route('apps.show', $other), '/').'"[^>]*>\s*<span[^>]*>CLD-02<\/span>\s*Cartera Claude/', $html);
    }

    public function test_hostile_stored_text_is_escaped(): void
    {
        $this->signInAs();
        $evil = '<script>alert(1)</script>';
        $app = $this->fullApp([
            'name' => $evil, 'description' => $evil, 'next_step' => $evil,
            'expected_impact' => $evil, 'risk_governance' => $evil, 'areas' => [$evil], 'owner_name' => $evil,
        ]);
        $other = TrackedApp::factory()->create(['code' => '<b>X</b>', 'name' => $evil]);
        $app->markOverlap($other);
        Correction::factory()->for($app, 'app')->create(['description' => $evil]);
        Correction::factory()->for($app, 'app')->done()->create(['description' => $evil]);

        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertStringNotContainsString($evil, $html);
        $this->assertStringNotContainsString('<b>X</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_multiline_fields_use_pre_line_css_instead_of_markup(): void
    {
        $this->signInAs();
        $app = $this->fullApp();

        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertStringNotContainsString('<br', $html);
        $this->assertStringContainsString('class="t-prose', $html);
        $this->assertMatchesRegularExpression('/\.t-prose\s*\{[^}]*white-space:\s*pre-line;/s', file_get_contents(resource_path('css/tracker.css')));
    }

    public function test_history_section_is_present_and_no_longer_a_placeholder(): void
    {
        $this->signInAs();

        $response = $this->get(route('apps.show', $this->fullApp()))->assertOk();

        $response->assertSee('Historial de cambios')->assertDontSee('registro de auditoría');
        $this->assertMatchesRegularExpression('/aria-labelledby="historial-titulo"/', $response->getContent());
    }

    public function test_back_link_returns_to_the_list_with_only_sanitised_filters(): void
    {
        $this->signInAs();
        $app = $this->fullApp();

        $html = $this->get(route('apps.show', $app).'?q=hola&company=sgx&view=board&status=bogus&evil=1&back=http://evil.test')->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<a href="([^"]*)"[^>]*>\s*(?:<span[^>]*>[^<]*<\/span>\s*)?Volver a la lista/', $html, $m));
        parse_str((string) parse_url(html_entity_decode($m[1]), PHP_URL_QUERY), $query);
        $this->assertSame(['q' => 'hola', 'company' => 'sgx', 'view' => 'board'], $query);
        $this->assertStringStartsWith(route('home'), html_entity_decode($m[1]));
        $this->assertStringNotContainsString('evil.test', $html);
    }

    public function test_back_link_ignores_the_referer(): void
    {
        $this->signInAs();
        $app = $this->fullApp();

        $html = $this->get(route('apps.show', $app), ['Referer' => 'https://evil.test/x'])->assertOk()->getContent();

        $this->assertStringNotContainsString('evil.test', $html);
    }

    // --- links from the list ---------------------------------------------

    public function test_list_rows_and_board_cards_link_to_the_detail_page(): void
    {
        $this->signInAs();
        $a = TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Cartera', 'status' => AppStatus::Pendiente]);
        $b = TrackedApp::factory()->create(['code' => 'CLD-02', 'name' => 'Inventario', 'status' => AppStatus::Produccion]);

        foreach (['/', '/?view=board'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            foreach ([$a, $b] as $app) {
                $this->assertMatchesRegularExpression(
                    '/<a href="'.preg_quote(route('apps.show', $app), '/').'[^"]*"[^>]*>\s*'.preg_quote($app->name, '/').'\s*<\/a>/',
                    $html,
                    "$url links ".$app->code,
                );
            }
        }
    }

    public function test_links_from_the_list_carry_the_active_filters_so_the_back_link_can_restore_them(): void
    {
        $this->signInAs();
        TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Cartera', 'company_scope' => CompanyScope::Sgx]);

        $html = $this->get('/?company=sgx&view=board')->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<a href="([^"]*apps\/APP-05[^"]*)"/', $html, $m));
        parse_str((string) parse_url(html_entity_decode($m[1]), PHP_URL_QUERY), $query);
        $this->assertSame(['company' => 'sgx', 'view' => 'board'], $query);
    }

    // --- page-level invariants -------------------------------------------

    public function test_ids_are_unique_and_there_is_one_h1(): void
    {
        $this->signInAs();
        $app = $this->fullApp();
        Comment::factory()->count(3)->for($app, 'app')->create();

        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();
        preg_match_all('/\sid="([^"]+)"/', $html, $matches);

        $this->assertSame(array_values(array_unique($matches[1])), $matches[1]);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSame(1, substr_count($html, '<main'));
    }

    public function test_brand_follows_the_signed_in_company_only(): void
    {
        $app = $this->fullApp();

        $this->signInAs(companySlug: 'derivados');
        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertStringContainsString('<html lang="es" data-brand="derivados">', $html);
        $this->assertStringNotContainsString('--brand-', $html);
        $this->assertStringNotContainsString('/images/glass/', $html);
    }
}
