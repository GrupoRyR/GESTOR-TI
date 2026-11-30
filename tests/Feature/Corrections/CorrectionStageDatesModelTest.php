<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Audit\AuditTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The stage (sin_empezar, iniciada, en_revision, desplegada) and the two dates of a correction. The stage stays
 * consistent with `status`, which the Panel API filters and changes: desplegada <=> done.
 */
class CorrectionStageDatesModelTest extends TestCase
{
    use RefreshDatabase;

    private ?TrackedApp $trackedApp = null;

    private function correction(array $attributes = []): Correction
    {
        $this->trackedApp ??= TrackedApp::factory()->create(['code' => 'APP-05']);

        return Correction::factory()->for($this->trackedApp, 'app')->create($attributes + ['description' => 'Cambiar el logo']);
    }

    /** @return list<AuditEntry> */
    private function entries(Correction $correction): array
    {
        return AuditEntry::query()
            ->where('auditable_type', $correction->getMorphClass())
            ->where('auditable_id', $correction->getKey())
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function test_a_new_correction_starts_pending_and_not_started(): void
    {
        $correction = $this->correction();

        $this->assertSame('sin_empezar', $correction->fresh()->getRawOriginal('stage'));
        $this->assertSame('pending', $correction->fresh()->getRawOriginal('status'));
        $this->assertNull($correction->fresh()->delivery_date);
        $this->assertNull($correction->fresh()->deployed_date);
    }

    public function test_the_four_stages_and_their_status_are_fixed(): void
    {
        $this->assertSame(['sin_empezar', 'iniciada', 'en_revision', 'desplegada'], array_keys(Correction::STAGES));
        $this->assertSame('Sin empezar', Correction::stageLabel('sin_empezar'));
        $this->assertSame('En revisión', Correction::stageLabel('en_revision'));
        $this->assertSame('pending', Correction::statusForStage('iniciada'));
        $this->assertSame('pending', Correction::statusForStage('en_revision'));
        $this->assertSame('done', Correction::statusForStage('desplegada'));
    }

    public function test_complete_moves_to_desplegada_and_reopen_to_en_revision(): void
    {
        $correction = $this->correction();

        $correction->complete(null);
        $this->assertSame('desplegada', $correction->fresh()->getRawOriginal('stage'));
        $this->assertSame('done', $correction->fresh()->getRawOriginal('status'));

        $correction->reopen();
        $this->assertSame('en_revision', $correction->fresh()->getRawOriginal('stage'));
        $this->assertSame('pending', $correction->fresh()->getRawOriginal('status'));
    }

    public function test_a_row_saved_as_done_or_pending_is_always_consistent(): void
    {
        $done = $this->correction(['status' => 'done']);
        $this->assertSame('desplegada', $done->fresh()->getRawOriginal('stage'));

        $pending = $this->correction(['status' => 'pending', 'stage' => 'desplegada']);
        $this->assertSame('en_revision', $pending->fresh()->getRawOriginal('stage'));
        $this->assertSame('pending', $pending->fresh()->getRawOriginal('status'));

        $started = $this->correction(['stage' => 'iniciada']);
        $this->assertSame('iniciada', $started->fresh()->getRawOriginal('stage'));
    }

    public function test_the_stage_factory_state_for_done_rows_is_desplegada(): void
    {
        $app = TrackedApp::factory()->create();
        $row = Correction::factory()->for($app, 'app')->done()->create();

        $this->assertSame('desplegada', $row->fresh()->getRawOriginal('stage'));
    }

    public function test_move_to_stage_between_pending_stages_changes_only_the_stage(): void
    {
        $correction = $this->correction();

        $correction->moveToStage('iniciada', null);

        $fresh = $correction->fresh();
        $this->assertSame('iniciada', $fresh->getRawOriginal('stage'));
        $this->assertSame('pending', $fresh->getRawOriginal('status'));
        $this->assertNull($fresh->completed_at);
    }

    public function test_moving_into_desplegada_completes_it_and_fills_the_deployment_date_with_today(): void
    {
        Carbon::setTestNow('2026-11-20 10:00:00');
        $user = User::factory()->create(['role' => UserRole::Admin]);
        $correction = $this->correction();

        $correction->moveToStage('desplegada', $user);

        $fresh = $correction->fresh();
        $this->assertSame('desplegada', $fresh->getRawOriginal('stage'));
        $this->assertTrue($fresh->isDone());
        $this->assertSame($user->id, $fresh->completed_by_user_id);
        $this->assertSame('2026-11-20', $fresh->deployed_date->format('Y-m-d'));
    }

    public function test_moving_into_desplegada_keeps_a_deployment_date_that_was_already_set(): void
    {
        $correction = $this->correction(['deployed_date' => '2026-11-18']);

        $correction->moveToStage('desplegada', null);

        $this->assertSame('2026-11-18', $correction->fresh()->deployed_date->format('Y-m-d'));
    }

    public function test_moving_out_of_desplegada_reopens_it_into_the_target_stage_and_clears_the_deployment_date(): void
    {
        $correction = $this->correction();
        $correction->moveToStage('desplegada', null);

        $correction->moveToStage('iniciada', null);

        $fresh = $correction->fresh();
        $this->assertSame('iniciada', $fresh->getRawOriginal('stage'));
        $this->assertSame('pending', $fresh->getRawOriginal('status'));
        $this->assertNull($fresh->completed_at);
        $this->assertNull($fresh->deployed_date);
    }

    public function test_an_unknown_stage_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->correction()->moveToStage('archivada', null);
    }

    public function test_the_dates_cast_to_dates(): void
    {
        $correction = $this->correction(['delivery_date' => '2026-11-28']);

        $this->assertSame('2026-11-28', $correction->fresh()->delivery_date->format('Y-m-d'));
    }

    public function test_overdue_needs_a_past_delivery_date_and_a_correction_that_is_not_deployed(): void
    {
        Carbon::setTestNow('2026-11-20 10:00:00');

        $this->assertTrue($this->correction(['delivery_date' => '2026-11-19'])->isOverdue());
        $this->assertFalse($this->correction(['delivery_date' => '2026-11-20'])->isOverdue(), 'today is not overdue');
        $this->assertFalse($this->correction(['delivery_date' => '2026-11-21'])->isOverdue());
        $this->assertFalse($this->correction()->isOverdue(), 'no date, no overdue');
        $this->assertFalse($this->correction(['delivery_date' => '2026-11-01', 'status' => 'done'])->isOverdue());
    }

    public function test_who_may_set_each_date(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Ana Admin']);
        $leo = User::factory()->create(['role' => UserRole::Reader, 'name' => 'Luis Henao']);
        $gerencia = User::factory()->create(['role' => UserRole::Gerencia, 'name' => 'Gina Gerencia']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'name' => 'Omar Owner']);

        $assigned = $this->correction(['assignee_name' => 'Luis Henao']);
        $nobody = $this->correction();

        // Delivery date: the item's assignee (name, any case) and admins.
        $this->assertTrue($assigned->deliveryDateEditableBy($admin));
        $this->assertTrue($assigned->deliveryDateEditableBy($leo));
        $this->assertFalse($assigned->deliveryDateEditableBy($gerencia));
        $this->assertFalse($assigned->deliveryDateEditableBy($owner));
        $this->assertFalse($assigned->deliveryDateEditableBy(null));
        $this->assertTrue($nobody->deliveryDateEditableBy($admin));
        $this->assertFalse($nobody->deliveryDateEditableBy($leo), 'an item without assignee: admins only');

        $leo->name = 'luis henao';
        $this->assertTrue($assigned->deliveryDateEditableBy($leo));

        // Deployment date: admins only, the assignee included.
        $this->assertTrue($assigned->deploymentDateEditableBy($admin));
        $this->assertFalse($assigned->deploymentDateEditableBy($leo));
        $this->assertFalse($assigned->deploymentDateEditableBy($gerencia));
        $this->assertFalse($assigned->deploymentDateEditableBy(null));
    }

    // --- audit --------------------------------------------------------------------------

    public function test_a_stage_move_between_pending_stages_is_audited_with_old_and_new_stage(): void
    {
        $correction = $this->correction();
        $correction->moveToStage('iniciada', null);

        $entry = last($this->entries($correction));
        $this->assertSame('stage_changed', $entry->event);
        $this->assertSame('sin_empezar', $entry->old_values['stage']);
        $this->assertSame('iniciada', $entry->new_values['stage']);
    }

    public function test_the_dates_are_audited_with_old_and_new_value(): void
    {
        $correction = $this->correction();

        $correction->delivery_date = '2026-11-28';
        $correction->save();
        $entry = last($this->entries($correction));
        $this->assertSame('dates_changed', $entry->event);
        $this->assertNull($entry->old_values['delivery_date']);
        $this->assertSame('2026-11-28', $entry->new_values['delivery_date']);

        $correction->deployed_date = '2026-12-02';
        $correction->save();
        $entry = last($this->entries($correction));
        $this->assertSame('dates_changed', $entry->event);
        $this->assertSame('2026-11-28', $entry->old_values['delivery_date']);
        $this->assertNull($entry->old_values['deployed_date']);
        $this->assertSame('2026-12-02', $entry->new_values['deployed_date']);
    }

    public function test_complete_and_reopen_events_still_exist_and_carry_the_stage(): void
    {
        $correction = $this->correction();
        $correction->complete(null);
        $correction->reopen();

        $events = array_map(fn (AuditEntry $entry) => $entry->event, $this->entries($correction));
        $this->assertSame(['created', 'completed', 'reopened'], $events);
        $entries = $this->entries($correction);
        $this->assertSame('desplegada', $entries[1]->new_values['stage']);
        $this->assertSame('en_revision', $entries[2]->new_values['stage']);
    }

    public function test_the_history_words_a_stage_move_and_a_date_change_in_spanish(): void
    {
        $correction = $this->correction();
        $correction->moveToStage('en_revision', null);
        $correction->delivery_date = '2026-11-28';
        $correction->save();

        $entries = $this->entries($correction);
        $stage = AuditTimeline::describe($entries[1], []);
        $this->assertSame('Movió una corrección a «En revisión»', $stage['title']);
        $this->assertSame([['label' => 'Etapa', 'old' => 'Sin empezar', 'new' => 'En revisión']], $stage['changes']);

        $dates = AuditTimeline::describe($entries[2], []);
        $this->assertSame('Cambió las fechas de una corrección', $dates['title']);
        $this->assertSame([['label' => 'Fecha de entrega', 'old' => 'Sin fecha', 'new' => '28/11/2026']], $dates['changes']);
    }

    public function test_the_history_of_a_drag_across_the_done_boundary_shows_the_stage_and_the_deployment_date(): void
    {
        Carbon::setTestNow('2026-11-20 10:00:00');
        $correction = $this->correction();
        $correction->moveToStage('desplegada', null);
        $correction->moveToStage('iniciada', null);

        $entries = $this->entries($correction);
        $completed = AuditTimeline::describe($entries[1], []);
        $this->assertSame([
            ['label' => 'Etapa', 'old' => null, 'new' => 'Desplegada'],
            ['label' => 'Fecha de despliegue', 'old' => null, 'new' => '20/11/2026'],
        ], $completed['changes']);

        $reopened = AuditTimeline::describe($entries[2], []);
        $this->assertSame([['label' => 'Etapa', 'old' => null, 'new' => 'Iniciada']], $reopened['changes']);
    }

    // --- migration ----------------------------------------------------------------------

    public function test_the_migration_backfills_existing_rows_and_is_safe_to_run_twice(): void
    {
        $app = TrackedApp::factory()->create();
        $pending = Correction::factory()->for($app, 'app')->create(['description' => 'Pendiente']);
        $done = Correction::factory()->for($app, 'app')->done()->create(['description' => 'Hecha']);

        // The state before the migration: no new columns, rows only know their status.
        Schema::table('app_corrections', function ($table) {
            $table->dropColumn(['stage', 'delivery_date', 'deployed_date']);
        });
        $this->assertFalse(Schema::hasColumn('app_corrections', 'stage'));

        $migration = require base_path('database/migrations/2026_11_22_000001_add_stage_and_dates_to_app_corrections_table.php');
        $migration->up();
        $migration->up();

        $this->assertSame('sin_empezar', DB::table('app_corrections')->where('id', $pending->id)->value('stage'));
        $this->assertSame('desplegada', DB::table('app_corrections')->where('id', $done->id)->value('stage'));
        $this->assertTrue(Schema::hasColumn('app_corrections', 'delivery_date'));
        $this->assertTrue(Schema::hasColumn('app_corrections', 'deployed_date'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('app_corrections', 'stage'));
        $this->assertFalse(Schema::hasColumn('app_corrections', 'delivery_date'));
    }
}
