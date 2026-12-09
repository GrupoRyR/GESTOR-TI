<?php

namespace Tests\Feature\GestionIa;

use App\Models\GestionIaMilestone;
use App\Models\GestionIaProgressSnapshot;
use App\Models\GestionIaProject;
use App\Support\GestionIa\ProgressHistory;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsProgressBoard;
use Tests\TestCase;

/**
 * G6b weekly history: `gestion-ia:progress-snapshot` stores, once a week, the percent and light of each active office
 * and the progress and status of each active milestone. A second run the same week changes nothing; archived data is
 * never stored; the screens read the trend from it. Invented data only.
 */
class GestionIaProgressSnapshotTest extends TestCase
{
    use BuildsProgressBoard;
    use RefreshDatabase;

    private function at(string $moment): void
    {
        $this->travelTo(CarbonImmutable::parse($moment, 'America/Bogota'));
    }

    /** @return array<string, array{progress: int, state: string, week: string}> keyed by office/milestone */
    private function rows(): array
    {
        return GestionIaProgressSnapshot::query()->with('project')->orderBy('id')->get()
            ->mapWithKeys(fn (GestionIaProgressSnapshot $row) => [
                $row->week_start->format('Y-m-d').' '.$row->project->office.'/'.$row->milestone_external_id => [
                    'progress' => $row->progress,
                    'state' => $row->state,
                ],
            ])->all();
    }

    private function board(): void
    {
        $ventas = $this->office('ventas', 'Panel de ventas');
        $this->milestone($ventas, 'alertas', 'Alertas', GestionIaMilestone::STATUS_BLOCKED, 60, $this->blockedBy('external'));
        $this->milestone($ventas, 'metas', 'Metas', GestionIaMilestone::STATUS_IN_PROGRESS, 70);
        $this->milestone($ventas, 'viejo', 'Archivado', GestionIaMilestone::STATUS_IN_PROGRESS, 5, null, [], ['archived_at' => now()]);

        $tesoreria = $this->office('tesoreria', 'Tesorería');
        $this->milestone($tesoreria, 'bancos', 'Bancos', GestionIaMilestone::STATUS_BLOCKED, 20, $this->blockedBy('decision'));

        $this->office('vacia', 'Oficina sin hitos');

        $cerrada = $this->office('cerrada', 'Oficina archivada', [], ['archived_at' => now()]);
        $this->milestone($cerrada, 'hito', 'Hito', GestionIaMilestone::STATUS_IN_PROGRESS, 50);
    }

    public function test_it_stores_each_active_office_and_milestone_once(): void
    {
        $this->at('2026-12-11 18:00:00');
        $this->board();

        $this->artisan('gestion-ia:progress-snapshot')
            ->expectsOutput('Gestión IA progress snapshot, week of 2026-12-07: 6 stored, 0 already there.')
            ->assertSuccessful();

        $this->assertSame([
            '2026-12-07 ventas/' => ['progress' => 65, 'state' => 'crit'],
            '2026-12-07 ventas/alertas' => ['progress' => 60, 'state' => 'blocked'],
            '2026-12-07 ventas/metas' => ['progress' => 70, 'state' => 'in_progress'],
            '2026-12-07 tesoreria/' => ['progress' => 20, 'state' => 'warn'],
            '2026-12-07 tesoreria/bancos' => ['progress' => 20, 'state' => 'blocked'],
            '2026-12-07 vacia/' => ['progress' => 0, 'state' => 'good'],
        ], $this->rows());
    }

    public function test_a_second_run_the_same_week_changes_nothing(): void
    {
        $this->at('2026-12-07 00:30:00');
        $this->board();
        $this->artisan('gestion-ia:progress-snapshot')->assertSuccessful();
        $before = GestionIaProgressSnapshot::query()->orderBy('id')->get()->map->getAttributes()->all();

        // Later the same ISO week (Sunday night, Bogotá), with the board moved on.
        $this->at('2026-12-13 23:50:00');
        GestionIaMilestone::query()->where('external_id', 'metas')->update(['progress' => 95]);

        $this->artisan('gestion-ia:progress-snapshot')
            ->expectsOutput('Gestión IA progress snapshot, week of 2026-12-07: 0 stored, 6 already there.')
            ->assertSuccessful();

        $this->assertSame($before, GestionIaProgressSnapshot::query()->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_the_next_week_stores_new_rows_and_the_trend_reads_the_last_one(): void
    {
        $this->at('2026-12-04 18:00:00');
        $this->board();
        $this->artisan('gestion-ia:progress-snapshot')->assertSuccessful();

        $this->at('2026-12-11 18:00:00');
        GestionIaMilestone::query()->where('external_id', 'metas')->update(['progress' => 90]);
        $this->artisan('gestion-ia:progress-snapshot')
            ->expectsOutput('Gestión IA progress snapshot, week of 2026-12-07: 6 stored, 0 already there.')
            ->assertSuccessful();

        $ventas = GestionIaProject::query()->where('office', 'ventas')->sole();
        $this->assertSame(75, GestionIaProgressSnapshot::query()->where('project_id', $ventas->id)
            ->where('milestone_external_id', '')->whereDate('week_start', '2026-12-07')->value('progress'));

        // On Monday the 14th, «a week ago» is the week of the 7th; two weeks of history for the line.
        $this->at('2026-12-14 09:00:00');
        $this->assertSame(['progress' => 75, 'weeks_ago' => 1], ProgressHistory::trend([$ventas->id])[$ventas->id]);
        $this->assertSame([65, 75], ProgressHistory::series([$ventas->id])[$ventas->id]);

        // Three weeks later with no run in between, it says so.
        $this->at('2026-12-28 09:00:00');
        $this->assertSame(['progress' => 75, 'weeks_ago' => 3], ProgressHistory::trend([$ventas->id])[$ventas->id]);
    }

    public function test_an_empty_board_stores_nothing_and_succeeds(): void
    {
        $this->at('2026-12-11 18:00:00');

        $this->artisan('gestion-ia:progress-snapshot')
            ->expectsOutput('Gestión IA progress snapshot, week of 2026-12-07: 0 stored, 0 already there.')
            ->assertSuccessful();

        $this->assertSame(0, GestionIaProgressSnapshot::query()->count());
        $this->assertSame([], ProgressHistory::trend([1]));
    }

    public function test_it_is_scheduled_weekly_on_friday_evening_bogota_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'gestion-ia:progress-snapshot'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('0 18 * * 5', $event->expression);
        $this->assertSame('America/Bogota', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertLessThanOrEqual(60, $event->expiresAt);
    }
}
