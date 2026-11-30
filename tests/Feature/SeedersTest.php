<?php

namespace Tests\Feature;

use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Models\Company;
use App\Models\TrackedApp;
use Database\Seeders\CompanySeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TrackedAppSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_seeder_creates_segurex_and_derivados(): void
    {
        $this->seed(CompanySeeder::class);

        $segurex = Company::query()->where('slug', 'segurex')->firstOrFail();
        $derivados = Company::query()->where('slug', 'derivados')->firstOrFail();

        $this->assertSame('Segurex', $segurex->name);
        $this->assertSame('Segurex LATAM S.A.S.', $segurex->legal_name);
        $this->assertSame('Derivados', $derivados->name);
        $this->assertSame('Soluciones y Derivados de Colombia S.A.S.', $derivados->legal_name);
        $this->assertSame(2, Company::query()->count());
    }

    public function test_company_seeder_is_idempotent_and_keeps_a_filled_tenant_id(): void
    {
        $this->seed(CompanySeeder::class);
        Company::query()->where('slug', 'segurex')->update(['tenant_id' => 'tenant-123']);
        $this->seed(CompanySeeder::class);

        $this->assertSame(2, Company::query()->count());
        $this->assertSame('tenant-123', Company::query()->where('slug', 'segurex')->value('tenant_id'));
    }

    public function test_database_seeder_runs_both_seeders_and_is_idempotent(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(2, Company::query()->count());
        $this->assertSame(23, TrackedApp::query()->count());
        $this->assertSame(2, DB::table('app_overlaps')->count());
    }

    public function test_inventory_matches_the_totals_of_the_original_artifact(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $this->assertSame(23, TrackedApp::query()->count());
        $this->assertSame(2, TrackedApp::query()->where('status', AppStatus::Produccion)->count());
        $this->assertSame(9, TrackedApp::query()->inConstruction()->count());
        $this->assertSame(5, TrackedApp::query()->where('status', AppStatus::EnPruebas)->count());
        $this->assertSame(4, TrackedApp::query()->where('status', AppStatus::EnDesarrollo)->count());
        $this->assertSame(12, TrackedApp::query()->where('status', AppStatus::Pendiente)->count());
        $this->assertSame(3, TrackedApp::query()->unprioritized()->count());
        $this->assertSame(40, (int) round(TrackedApp::query()->avg('progress')));
    }

    public function test_priority_ranks_one_to_twenty_are_each_used_once(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $ranks = TrackedApp::query()->whereNotNull('priority_rank')->pluck('priority_rank')->sort()->values()->all();

        $this->assertSame(range(1, 20), $ranks);
    }

    public function test_inventory_has_17_ti_apps_and_6_claude_apps_with_their_codes(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $this->assertSame(17, TrackedApp::query()->where('origin', AppOrigin::Ti)->count());
        $this->assertSame(6, TrackedApp::query()->where('origin', AppOrigin::Claude)->count());
        $this->assertSame(
            array_merge(
                array_map(fn (int $n) => sprintf('APP-%02d', $n), range(1, 17)),
                array_map(fn (int $n) => sprintf('CLD-%02d', $n), range(1, 6)),
            ),
            TrackedApp::query()->orderBy('id')->pluck('code')->all(),
        );
    }

    public function test_no_seeded_name_starts_with_the_stray_ordinal_mark(): void
    {
        $this->seed(TrackedAppSeeder::class);

        foreach (TrackedApp::query()->pluck('name') as $name) {
            $this->assertStringStartsNotWith('º', $name);
            $this->assertSame(trim($name), $name);
        }
        $this->assertSame('Gestor HSE', TrackedApp::query()->where('code', 'APP-04')->value('name'));
        $this->assertSame('Gestor Cartera', TrackedApp::query()->where('code', 'APP-05')->value('name'));
    }

    public function test_clean_name_strips_a_leading_ordinal_mark_and_spaces(): void
    {
        $this->assertSame('Gestor HSE', TrackedAppSeeder::cleanName('º Gestor HSE'));
        $this->assertSame('Gestor Cartera', TrackedAppSeeder::cleanName('ºGestor Cartera'));
        $this->assertSame('Gestor Cartera', TrackedAppSeeder::cleanName('  º  Gestor Cartera '));
        $this->assertSame('Control Interno', TrackedAppSeeder::cleanName('Control Interno'));
    }

    public function test_app_05_carries_the_extra_known_facts(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $app = TrackedApp::query()->where('code', 'APP-05')->firstOrFail();

        $this->assertSame(CompanyScope::Grupo, $app->company_scope);
        $this->assertSame('Miguel Angel Martinez', $app->owner_name);
        $this->assertSame('2026-11-30', $app->target_date->toDateString());
        // The old free-text column is no longer written; the text became one pending correction.
        $this->assertNull($app->pending_corrections);
        $this->assertSame(['Marca de la empresa, próximos módulos'], $app->corrections()->pluck('description')->all());
        $this->assertSame(['pending'], $app->corrections()->pluck('status')->all());
        $this->assertSame(['Cartera', 'Ventas'], $app->areas);
        $this->assertSame(PriorityTier::Inmediato, $app->priority_tier);
        $this->assertTrue($app->possible_duplicate);
    }

    public function test_unknown_fields_stay_null_everywhere_else(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $others = TrackedApp::query()->where('code', '!=', 'APP-05')->get();

        $this->assertCount(22, $others);
        foreach ($others as $app) {
            foreach (['company_scope', 'owner_name', 'owner_user_id', 'target_date', 'next_step', 'pending_corrections', 'expected_impact', 'risk_governance'] as $field) {
                $this->assertNull($app->{$field}, $app->code.'.'.$field);
            }
            $this->assertSame(0, $app->corrections()->count(), $app->code.' corrections');
        }
    }

    public function test_app_17_has_no_areas_and_no_description(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $app = TrackedApp::query()->where('code', 'APP-17')->firstOrFail();

        $this->assertNull($app->areas);
        $this->assertNull($app->description);
        $this->assertSame(AppStatus::EnPruebas, $app->status);
        $this->assertSame(80, $app->progress);
        $this->assertSame(20, $app->priority_rank);
    }

    public function test_truncated_descriptions_keep_only_the_visible_text_without_an_ellipsis(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $this->assertSame(
            'Gestión de EPP con supervisores, presupuesto conectado al inve',
            TrackedApp::query()->where('code', 'APP-04')->value('description'),
        );
        foreach (TrackedApp::query()->pluck('description') as $description) {
            $this->assertStringEndsNotWith('...', (string) $description);
            $this->assertStringEndsNotWith('…', (string) $description);
        }
    }

    public function test_unprioritized_apps_are_app_09_cld_02_and_cld_03(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $this->assertEqualsCanonicalizing(
            ['APP-09', 'CLD-02', 'CLD-03'],
            TrackedApp::query()->unprioritized()->pluck('code')->all(),
        );
        $this->assertNull(TrackedApp::query()->where('code', 'APP-09')->value('priority_tier'));
    }

    public function test_the_known_overlap_is_stored_in_both_directions(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $app05 = TrackedApp::query()->where('code', 'APP-05')->firstOrFail();
        $cld02 = TrackedApp::query()->where('code', 'CLD-02')->firstOrFail();

        $this->assertSame([$cld02->id], $app05->overlaps()->pluck('apps.id')->all());
        $this->assertSame([$app05->id], $cld02->overlaps()->pluck('apps.id')->all());
    }

    public function test_inventory_tiers_are_seeded_explicitly_despite_guarded_columns(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $this->assertSame(8, TrackedApp::query()->where('priority_tier', PriorityTier::Inmediato)->count());
        $this->assertSame(3, TrackedApp::query()->where('priority_tier', PriorityTier::Corto)->count());
        $this->assertSame(9, TrackedApp::query()->where('priority_tier', PriorityTier::Mediano)->count());
        $this->assertSame(3, TrackedApp::query()->whereNull('priority_tier')->count());
        $this->assertSame(1, TrackedApp::query()->where('code', 'APP-01')->value('priority_rank'));
        $this->assertSame(PriorityTier::Corto, TrackedApp::query()->where('code', 'APP-16')->firstOrFail()->priority_tier);
    }

    public function test_seeding_twice_leaves_23_apps_and_2_overlap_rows(): void
    {
        $this->seed(TrackedAppSeeder::class);
        $this->seed(TrackedAppSeeder::class);

        $this->assertSame(23, TrackedApp::query()->count());
        $this->assertSame(2, DB::table('app_overlaps')->count());
    }

    public function test_reseeding_keeps_status_progress_and_priority_edited_in_the_app(): void
    {
        $this->seed(TrackedAppSeeder::class);
        TrackedApp::query()->where('code', 'APP-01')->update(['status' => AppStatus::Pendiente, 'progress' => 5, 'name' => 'Changed']);
        TrackedApp::query()->where('code', 'APP-02')->update(['priority_rank' => 99]);

        $this->seed(TrackedAppSeeder::class);

        $app01 = TrackedApp::query()->where('code', 'APP-01')->firstOrFail();
        $this->assertSame(AppStatus::Pendiente, $app01->status);
        $this->assertSame(5, $app01->progress);
        $this->assertSame('Changed', $app01->name);
        $this->assertSame(99, TrackedApp::query()->where('code', 'APP-02')->value('priority_rank'));
        $this->assertSame(23, TrackedApp::query()->count());
    }

    public function test_app_seeder_writes_nothing_when_the_table_is_not_empty(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-50', 'priority_rank' => 1]);

        $this->seed(TrackedAppSeeder::class);

        $this->assertSame(1, TrackedApp::query()->count());
        $this->assertSame(0, DB::table('app_overlaps')->count());
    }
}
