<?php

namespace Tests\Feature\Modules;

use App\Models\AppModule;
use App\Models\AuditEntry;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Support\Audit\AuditTimeline;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The module catalog at the data level: the table and its indexes, the link from a correction (set null when the
 * module goes away), the comparison key, the audit entries and how the history words them.
 */
class AppModuleModelTest extends TestCase
{
    use RefreshDatabase;

    private function app(string $code = 'APP-05'): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => $code]);
    }

    private function module(TrackedApp $app, string $name): AppModule
    {
        return AppModule::factory()->for($app, 'app')->create(['name' => $name]);
    }

    /** @return list<AuditEntry> */
    private function entries(AppModule $module): array
    {
        return AuditEntry::query()
            ->where('auditable_type', $module->getMorphClass())
            ->where('auditable_id', $module->id)
            ->orderBy('id')->get()->all();
    }

    public function test_the_table_has_the_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('app_modules', ['id', 'app_id', 'name', 'name_key', 'created_at', 'updated_at']));
    }

    public function test_the_key_is_filled_from_the_name_on_create_and_on_rename(): void
    {
        $module = $this->module($this->app(), 'Ventas Región Ñandú');
        $this->assertSame('ventas región ñandú', $module->name_key);

        $module->name = 'COMPRAS';
        $module->save();

        $this->assertSame('compras', $module->fresh()->name_key);
    }

    public function test_a_name_is_unique_inside_an_app_whatever_the_case(): void
    {
        $app = $this->app();
        $this->module($app, 'Ventas');

        $this->expectException(QueryException::class);
        $this->module($app, 'vENTAS');
    }

    public function test_two_apps_may_use_the_same_module_name(): void
    {
        $this->module($this->app('APP-01'), 'Ventas');
        $this->module($this->app('APP-02'), 'Ventas');

        $this->assertSame(2, AppModule::query()->count());
    }

    public function test_modules_are_listed_alphabetically_ignoring_case(): void
    {
        $app = $this->app();
        foreach (['compras', 'Ventas', 'Almacén'] as $name) {
            $this->module($app, $name);
        }

        $this->assertSame(['Almacén', 'compras', 'Ventas'], $app->modules()->pluck('name')->all());
    }

    public function test_deleting_a_module_keeps_its_corrections_without_a_module(): void
    {
        $app = $this->app();
        $module = $this->module($app, 'Ventas');
        $correction = Correction::factory()->for($app, 'app')->create(['module_id' => $module->id]);
        $this->assertSame($module->id, $correction->fresh()->module_id);

        $module->delete();

        $this->assertNotNull(Correction::query()->find($correction->id));
        $this->assertNull($correction->fresh()->module_id);
        $this->assertNull($correction->fresh()->module);
    }

    public function test_deleting_an_app_deletes_its_modules(): void
    {
        $app = $this->app();
        $this->module($app, 'Ventas');
        DB::table('apps')->where('id', $app->id)->delete();

        $this->assertSame(0, AppModule::query()->count());
    }

    public function test_a_correction_cannot_point_at_a_module_that_does_not_exist(): void
    {
        $this->expectException(QueryException::class);
        DB::table('app_corrections')->insert([
            'app_id' => $this->app()->id, 'module_id' => 99999, 'description' => 'x', 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_migration_can_go_back_and_forward(): void
    {
        $migration = require database_path('migrations/2026_11_10_000002_create_app_modules_table.php');
        $this->assertInstanceOf(Migration::class, $migration);
        $app = $this->app();
        $module = $this->module($app, 'Ventas');
        $correction = Correction::factory()->for($app, 'app')->create(['module_id' => $module->id]);
        // The module of the correction is cleared first: down() drops the table the link points at.
        DB::table('app_corrections')->where('id', $correction->id)->update(['module_id' => null]);

        $migration->down();
        $this->assertFalse(Schema::hasTable('app_modules'));
        $this->assertTrue(Schema::hasColumn('app_corrections', 'module_id'));
        $this->assertSame(1, Correction::query()->count());

        $migration->up();
        $this->assertTrue(Schema::hasTable('app_modules'));
        $this->assertSame(1, Correction::query()->count());
    }

    public function test_up_clears_a_stray_module_value_before_adding_the_link(): void
    {
        $migration = require database_path('migrations/2026_11_10_000002_create_app_modules_table.php');
        $app = $this->app();
        $correction = Correction::factory()->for($app, 'app')->create();
        $migration->down();
        DB::table('app_corrections')->where('id', $correction->id)->update(['module_id' => 777]);

        $migration->up();

        $this->assertNull(DB::table('app_corrections')->where('id', $correction->id)->value('module_id'));
    }

    // --- audit --------------------------------------------------------------------------------

    public function test_create_rename_and_delete_are_audited_under_the_app(): void
    {
        $app = $this->app();
        $module = $this->module($app, 'Ventas');
        $module->name = 'Ventas web';
        $module->save();
        $module->delete();

        $entries = $this->entries($module);

        $this->assertSame(['created', 'renamed', 'deleted'], array_map(fn ($e) => $e->event, $entries));
        $this->assertSame([$app->id, $app->id, $app->id], array_map(fn ($e) => $e->app_id, $entries));
        $this->assertSame(['module_id' => $module->id, 'name' => 'Ventas'], $entries[0]->new_values);
        $this->assertSame(['module_id' => $module->id, 'name' => 'Ventas'], $entries[1]->old_values);
        $this->assertSame(['module_id' => $module->id, 'name' => 'Ventas web'], $entries[1]->new_values);
        $this->assertSame(['module_id' => $module->id, 'name' => 'Ventas web'], $entries[2]->old_values);
    }

    public function test_saving_without_a_name_change_writes_no_audit_entry(): void
    {
        $module = $this->module($this->app(), 'Ventas');
        $module->touch();

        $this->assertCount(1, $this->entries($module));
    }

    public function test_a_correction_entry_keeps_the_module_name_even_after_the_module_is_deleted(): void
    {
        $app = $this->app();
        $module = $this->module($app, 'Ventas');
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo', 'module_id' => $module->id]);
        $module->delete();

        $entry = AuditEntry::query()->where('auditable_type', $correction->getMorphClass())->where('auditable_id', $correction->id)->sole();

        $this->assertSame($module->id, $entry->new_values['module_id']);
        $this->assertSame('Ventas', $entry->new_values['module']);
    }

    public function test_the_history_words_module_and_correction_entries(): void
    {
        $app = $this->app();
        $module = $this->module($app, 'Ventas');
        $module->name = 'Ventas web';
        $module->save();
        Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo', 'module_id' => $module->id]);
        Correction::factory()->for($app, 'app')->create(['description' => 'Sin módulo aquí']);
        $module->delete();

        $events = collect(AuditTimeline::forApp($app->fresh())['entries'])->keyBy(fn ($e) => $e['title'].'|'.$e['excerpt']);

        $this->assertTrue($events->has('Agregó un módulo|Ventas'));
        $this->assertTrue($events->has('Renombró un módulo|Ventas → Ventas web'));
        $this->assertTrue($events->has('Eliminó un módulo|Ventas web'));
        $this->assertTrue($events->has('Agregó una corrección|[Ventas web] Cambiar el logo'));
        $this->assertTrue($events->has('Agregó una corrección|Sin módulo aquí'));
    }

    public function test_old_correction_entries_without_a_module_still_render(): void
    {
        $app = $this->app();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Antigua']);
        $entry = AuditEntry::query()->where('auditable_id', $correction->id)->where('auditable_type', $correction->getMorphClass())->sole();

        // An entry written before modules existed has no module keys at all.
        $entry->new_values = ['correction_id' => $correction->id, 'status' => 'pending', 'description' => 'Antigua'];
        $described = AuditTimeline::describe($entry, []);

        $this->assertSame('Agregó una corrección', $described['title']);
        $this->assertSame('Antigua', $described['excerpt']);
    }
}
