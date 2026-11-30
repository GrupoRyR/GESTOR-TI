<?php

namespace Tests\Feature\Corrections;

use App\Models\Correction;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The migration that turns the old free-text column into separate corrections: how it splits the text,
 * that it copies without touching the old column, that running it again is harmless and that going back
 * writes the still-pending ones into the old column.
 */
class CorrectionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_10_000001_create_app_corrections_table.php');
    }

    /** An app whose old column holds the given text, created without events (no audit, no mail). */
    private function appWithText(string $code, ?string $text): TrackedApp
    {
        $app = TrackedApp::withoutEvents(fn () => TrackedApp::factory()->create(['code' => $code]));
        DB::table('apps')->where('id', $app->id)->update(['pending_corrections' => $text]);

        return $app;
    }

    /** The database as it was before the migration, so up() can be run against realistic data. */
    private function withoutTable(): void
    {
        Schema::drop('app_corrections');
    }

    /** @return list<string> */
    private function descriptions(TrackedApp $app): array
    {
        return DB::table('app_corrections')->where('app_id', $app->id)->orderBy('id')->pluck('description')->all();
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function texts(): array
    {
        return [
            'one line' => ['Marca de la empresa, próximos módulos', ['Marca de la empresa, próximos módulos']],
            'dash bullets' => ["- Uno\n- Dos", ['Uno', 'Dos']],
            'other bullets' => ["* Uno\n• Dos\n· Tres\n– Cuatro\n— Cinco", ['Uno', 'Dos', 'Tres', 'Cuatro', 'Cinco']],
            'numbers' => ["1. Uno\n2) Dos\n10. Tres", ['Uno', 'Dos', 'Tres']],
            'blank lines and spaces' => ["\n  Uno  \n\n\t\n Dos\n\n", ['Uno', 'Dos']],
            'windows and old mac line breaks' => ["Uno\r\nDos\rTres", ['Uno', 'Dos', 'Tres']],
            'a marker alone is dropped' => ["-\n*\n1.\nUno", ['Uno']],
            'a marker without a space is part of the text' => ["-5% de error\n1.5 meses\n*nota*", ['-5% de error', '1.5 meses', '*nota*']],
            'only white space' => ["  \n \r\n\t", []],
            'empty' => ['', []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('texts')]
    public function test_the_text_is_split_into_one_correction_per_line(string $text, array $expected): void
    {
        $this->assertSame($expected, $this->migration()->splitLines($text));
    }

    public function test_up_copies_each_line_as_a_pending_correction_and_leaves_the_old_column_alone(): void
    {
        $this->withoutTable();
        $with = $this->appWithText('APP-01', "- Cambiar el logo\n\n2. Agregar el módulo de ventas");
        $one = $this->appWithText('APP-02', 'Solo una');
        $null = $this->appWithText('APP-03', null);
        $empty = $this->appWithText('APP-04', "  \n");

        $this->migration()->up();

        $this->assertSame(['Cambiar el logo', 'Agregar el módulo de ventas'], $this->descriptions($with));
        $this->assertSame(['Solo una'], $this->descriptions($one));
        $this->assertSame([], $this->descriptions($null));
        $this->assertSame([], $this->descriptions($empty));
        $this->assertSame(['pending', 'pending', 'pending'], DB::table('app_corrections')->orderBy('id')->pluck('status')->all());
        $this->assertSame([null, null, null], DB::table('app_corrections')->orderBy('id')->pluck('created_by_user_id')->all());
        // The old column keeps exactly what it had.
        $this->assertSame("- Cambiar el logo\n\n2. Agregar el módulo de ventas", DB::table('apps')->where('id', $with->id)->value('pending_corrections'));
        $this->assertSame('Solo una', DB::table('apps')->where('id', $one->id)->value('pending_corrections'));
    }

    public function test_up_does_not_cut_a_line_longer_than_what_the_form_accepts(): void
    {
        $this->withoutTable();
        $long = str_repeat('a', 4800);
        $app = $this->appWithText('APP-01', $long);

        $this->migration()->up();

        $this->assertSame([$long], $this->descriptions($app));
    }

    public function test_up_is_harmless_when_run_again(): void
    {
        $this->withoutTable();
        $app = $this->appWithText('APP-01', "Uno\nDos");

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(['Uno', 'Dos'], $this->descriptions($app));
    }

    public function test_the_copy_is_not_audited_and_sends_nothing(): void
    {
        $this->withoutTable();
        $this->appWithText('APP-01', 'Uno');
        $entries = DB::table('audit_log')->count();
        $outbox = DB::table('outbound_emails')->count();

        $this->migration()->up();

        $this->assertSame($entries, DB::table('audit_log')->count());
        $this->assertSame($outbox, DB::table('outbound_emails')->count());
    }

    public function test_down_writes_the_pending_corrections_back_and_drops_the_table(): void
    {
        $this->withoutTable();
        $with = $this->appWithText('APP-01', "- Uno\n- Dos");
        $allDone = $this->appWithText('APP-02', 'Hecha');
        $untouched = $this->appWithText('APP-03', "Texto viejo\nsin filas");
        $this->migration()->up();
        // The table was rebuilt as the first migration made it: the later migration adds the kind and the responsible.
        (require database_path('migrations/2026_11_11_000002_add_assignee_and_kind_to_app_corrections_table.php'))->up();
        // The model also writes the stage and the two dates.
        (require database_path('migrations/2026_11_22_000001_add_stage_and_dates_to_app_corrections_table.php'))->up();

        // Changes made while the table existed: a new pending one, a completed one.
        $new = new Correction(['description' => 'Nueva desde la pantalla']);
        $new->app_id = $with->id;
        $new->save();
        Correction::query()->where('app_id', $with->id)->where('description', 'Uno')->firstOrFail()->complete(User::factory()->create());
        Correction::query()->where('app_id', $allDone->id)->firstOrFail()->complete(User::factory()->create());

        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('app_corrections'));
        $this->assertSame("Dos\nNueva desde la pantalla", DB::table('apps')->where('id', $with->id)->value('pending_corrections'));
        $this->assertNull(DB::table('apps')->where('id', $allDone->id)->value('pending_corrections'));
        // An app that never had rows keeps its text.
        $this->assertSame("Texto viejo\nsin filas", DB::table('apps')->where('id', $untouched->id)->value('pending_corrections'));
    }

    public function test_a_new_correction_has_no_module(): void
    {
        $app = TrackedApp::factory()->create();
        $correction = Correction::factory()->for($app, 'app')->create();

        // The link to the module catalog (foreign key, set null on delete) is covered by AppModuleMigrationTest.
        $this->assertNull(DB::table('app_corrections')->where('id', $correction->id)->value('module_id'));
    }
}
