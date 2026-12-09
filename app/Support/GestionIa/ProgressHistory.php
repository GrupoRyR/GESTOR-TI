<?php

namespace App\Support\GestionIa;

use App\Models\GestionIaMilestone;
use App\Models\GestionIaProgressSnapshot;
use App\Models\GestionIaProject;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The weekly history of the progress board (G6b): a photo of each active office's percent and light, and of each active
 * milestone's progress and status, once a week, so the screens can show the trend («hace una semana: 20 %»).
 *
 * - The week is the ISO week in Bogotá time, stored as its Monday (`week_start`).
 * - snapshot() is idempotent per week: the first run of a week wins and a later run the same week changes nothing (the
 *   unique key, insert-or-ignore). An office or milestone that appears later in the week gets its row on the next run.
 * - Archived offices and milestones are never stored. Numbers, states and ids only, never a text of the hub.
 * - The trend compares today's board with the latest week BEFORE the current one, so this week's own row never reads
 *   as «a week ago».
 */
final class ProgressHistory
{
    public const TIMEZONE = 'America/Bogota';

    /** How many past weeks the sparkline of the clean view draws, before today's point. */
    public const SERIES_WEEKS = 6;

    /** The Monday of the ISO week of this moment, in Bogotá. */
    public static function weekStart(?CarbonInterface $now = null): CarbonImmutable
    {
        $local = CarbonImmutable::instance($now ?? now())->setTimezone(self::TIMEZONE);

        return CarbonImmutable::create($local->year, $local->month, $local->day, 0, 0, 0, self::TIMEZONE)->startOfWeek(CarbonInterface::MONDAY);
    }

    /**
     * Stores this week's photo of the board.
     *
     * @return array{week: string, stored: int, kept: int}
     */
    public static function snapshot(?CarbonInterface $now = null): array
    {
        $monday = self::weekStart($now);
        // The same storage format Eloquent gives a `date` cast, so the unique key compares equal values on every driver.
        $week = (string) (new GestionIaProgressSnapshot)->fromDateTime($monday);
        $stamp = now();

        $rows = [];
        $projects = GestionIaProject::query()->active()->with('milestones')->orderBy('id')->get();
        foreach ($projects as $project) {
            $rows[] = self::row($week, $project->id, GestionIaProgressSnapshot::OFFICE, ProgressBoard::percent($project->milestones), ProgressBoard::light($project->milestones), $stamp);
            foreach ($project->milestones as $milestone) {
                /** @var GestionIaMilestone $milestone */
                $rows[] = self::row($week, $project->id, (string) $milestone->external_id, max(0, min(100, (int) $milestone->progress)), (string) $milestone->status, $stamp);
            }
        }

        $stored = $rows === [] ? 0 : DB::transaction(fn () => GestionIaProgressSnapshot::query()->insertOrIgnore($rows));

        return ['week' => $monday->format('Y-m-d'), 'stored' => $stored, 'kept' => count($rows) - $stored];
    }

    /**
     * The latest office row of a week before the current one, per project: its percent and how many weeks ago it was.
     *
     * @param  list<int>  $projectIds
     * @return array<int, array{progress: int, weeks_ago: int}>
     */
    public static function trend(array $projectIds, ?CarbonInterface $now = null): array
    {
        $current = self::weekStart($now);
        $trend = [];
        foreach (self::officeRows($projectIds, $current) as $projectId => $rows) {
            $row = $rows[count($rows) - 1];
            $trend[$projectId] = [
                'progress' => $row['progress'],
                'weeks_ago' => max(1, intdiv((int) round(CarbonImmutable::parse($row['week'], self::TIMEZONE)->diffInDays($current)), 7)),
            ];
        }

        return $trend;
    }

    /**
     * The office percents of the last weeks before the current one, oldest first, at most SERIES_WEEKS per project.
     *
     * @param  list<int>  $projectIds
     * @return array<int, list<int>>
     */
    public static function series(array $projectIds, ?CarbonInterface $now = null): array
    {
        return array_map(
            fn (array $rows) => array_column($rows, 'progress'),
            self::officeRows($projectIds, self::weekStart($now)),
        );
    }

    /**
     * The points of a sparkline in a 112 x 32 box (percent 0 at the bottom, 100 at the top) and the last point.
     *
     * @param  list<int>  $values
     * @return array{0: string, 1: array{0: string, 1: string}}
     */
    public static function sparkline(array $values): array
    {
        $width = 112;
        $height = 32;
        $pad = 3;
        $values = array_values($values) ?: [0];
        $steps = max(1, count($values) - 1);

        $points = [];
        foreach ($values as $i => $value) {
            $x = count($values) === 1 ? $width - $pad : $pad + $i * ($width - 2 * $pad) / $steps;
            $y = $height - $pad - max(0, min(100, $value)) / 100 * ($height - 2 * $pad);
            $points[] = [number_format($x, 1, '.', ''), number_format($y, 1, '.', '')];
        }

        return [implode(' ', array_map(fn (array $point) => $point[0].','.$point[1], $points)), $points[count($points) - 1]];
    }

    /**
     * @param  list<int>  $projectIds
     * @return array<int, list<array{week: string, progress: int}>>
     */
    private static function officeRows(array $projectIds, CarbonImmutable $current): array
    {
        if ($projectIds === []) {
            return [];
        }

        $rows = GestionIaProgressSnapshot::query()
            ->whereIn('project_id', $projectIds)
            ->where('milestone_external_id', GestionIaProgressSnapshot::OFFICE)
            ->where('week_start', '<', (new GestionIaProgressSnapshot)->fromDateTime($current))
            ->orderBy('project_id')->orderByDesc('week_start')
            ->get(['project_id', 'week_start', 'progress']);

        $byProject = [];
        foreach ($rows as $row) {
            if (count($byProject[$row->project_id] ?? []) < self::SERIES_WEEKS) {
                $byProject[$row->project_id][] = ['week' => $row->week_start->format('Y-m-d'), 'progress' => (int) $row->progress];
            }
        }

        return array_map('array_reverse', $byProject);
    }

    /** @return array<string, mixed> */
    private static function row(string $week, int $projectId, string $milestone, int $progress, string $state, CarbonInterface $stamp): array
    {
        return [
            'week_start' => $week,
            'project_id' => $projectId,
            'milestone_external_id' => $milestone,
            'progress' => $progress,
            'state' => $state,
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ];
    }
}
