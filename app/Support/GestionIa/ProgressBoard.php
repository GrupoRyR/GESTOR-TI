<?php

namespace App\Support\GestionIa;

use App\Models\Correction;
use App\Models\GestionIaMilestone;
use App\Models\GestionIaProject;
use App\Models\GestionIaTask;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The read side of the progress board (G6b): what the «Progreso» screens show, built from the hub's copy (G6a, contract
 * 1.4), each app's kanban and the owner's tasks (contract 1.3). Reading never writes anything.
 *
 * - Only active offices and milestones: archived ones never show.
 * - An office's percent is the average of its active milestones' progress, rounded (0 without milestones). The progress
 *   of each milestone is the coordinator's estimate; the Tracker does not compute it from the steps.
 * - The traffic light (light): red `crit` when an active milestone is blocked by a third party (`external`); amber `warn`
 *   when one waits for the user, another office or a decision; green `good` otherwise. Every light carries a word and an
 *   icon on the screens, never the colour alone.
 * - The kanban of an office is the open corrections and «novedades» of the tracked apps whose code the hub listed; an
 *   office with no known app has no kanban (null), only its progress and tasks.
 * - The owner's tasks of an office are its pending tasks (contract 1.3), joined by `office`.
 *
 * Every text here is the hub's data and the views print it escaped.
 */
final class ProgressBoard
{
    public const GOOD = 'good';

    public const WARN = 'warn';

    public const CRIT = 'crit';

    /** The word each light shows beside its colour and icon. */
    public const WORDS = [self::GOOD => 'Avanza', self::WARN => 'Espera', self::CRIT => 'Frenado'];

    /** The same states in business language, for the clean view. */
    public const BUSINESS_WORDS = [
        self::GOOD => 'Avanza según lo previsto',
        self::WARN => 'Espera una decisión interna',
        self::CRIT => 'Detenido por un tercero',
    ];

    /** The overview's order: what is stopped first. */
    private const SEVERITY = [self::CRIT => 0, self::WARN => 1, self::GOOD => 2];

    /** How far back the project page counts the deployed kanban items. */
    public const DEPLOYED_DAYS = 30;

    private const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    private const LONG_MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    /** `28 nov 2026`. */
    public static function date(CarbonInterface $date): string
    {
        return $date->day.' '.self::MONTHS[$date->month - 1].' '.$date->year;
    }

    /** `Semana del 7 al 11 de diciembre de 2026` (Monday to Friday), or across months `del 30 de noviembre al 4 de diciembre`. */
    public static function week(CarbonInterface $now): string
    {
        $monday = ProgressHistory::weekStart($now);
        $friday = $monday->addDays(4);
        $end = $friday->day.' de '.self::LONG_MONTHS[$friday->month - 1].' de '.$friday->year;
        $start = $monday->month === $friday->month
            ? (string) $monday->day
            : $monday->day.' de '.self::LONG_MONTHS[$monday->month - 1].($monday->year === $friday->year ? '' : ' de '.$monday->year);

        return 'Semana del '.$start.' al '.$end;
    }

    /** `1 día`, `8 días`. */
    public static function days(int $days): string
    {
        return $days.' '.($days === 1 ? 'día' : 'días');
    }

    /** `hace una semana: 20 %`, `hace 3 semanas: 20 %`. */
    public static function trendLabel(array $trend): string
    {
        $ago = $trend['weeks_ago'] === 1 ? 'hace una semana' : 'hace '.$trend['weeks_ago'].' semanas';

        return $ago.': '.$trend['progress'].' %';
    }

    /**
     * The light of an office from its active milestones.
     *
     * @param  iterable<GestionIaMilestone>  $milestones
     */
    public static function light(iterable $milestones): string
    {
        $light = self::GOOD;
        foreach ($milestones as $milestone) {
            $tone = self::milestoneTone($milestone);
            if ($tone !== null && self::SEVERITY[$tone] < self::SEVERITY[$light]) {
                $light = $tone;
            }
        }

        return $light;
    }

    /** `crit` for a milestone blocked by a third party, `warn` for any other blocked one, null when it is not blocked. */
    public static function milestoneTone(GestionIaMilestone $milestone): ?string
    {
        if (! $milestone->isBlocked()) {
            return null;
        }

        return $milestone->blocked_kind === 'external' ? self::CRIT : self::WARN;
    }

    /**
     * The office's percent: the rounded average of its active milestones' progress, 0 without milestones.
     *
     * @param  iterable<GestionIaMilestone>  $milestones
     */
    public static function percent(iterable $milestones): int
    {
        $values = collect($milestones)->map(fn (GestionIaMilestone $milestone) => max(0, min(100, (int) $milestone->progress)));

        return $values->isEmpty() ? 0 : (int) round($values->avg());
    }

    /**
     * The main blocker in one sentence, for the card: for a red or amber office, the oldest milestone blocked at that
     * level (who, why, since when); for a green one, the next milestone not done.
     *
     * @param  Collection<int, GestionIaMilestone>  $milestones  active, in the hub's order
     * @return array{tone: string, lead: string, text: ?string, who: ?string, milestone: ?string, since: ?CarbonImmutable, days: ?int, target: ?CarbonImmutable}
     */
    public static function blocker(Collection $milestones, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $light = self::light($milestones);

        if ($light !== self::GOOD) {
            /** @var GestionIaMilestone $milestone */
            $milestone = $milestones
                ->filter(fn (GestionIaMilestone $m) => self::milestoneTone($m) === $light)
                ->sortBy(fn (GestionIaMilestone $m) => [$m->blocked_since?->format('Y-m-d') ?? '9999-12-31', $m->position, $m->id])
                ->first();
            $since = $milestone->blocked_since === null ? null : CarbonImmutable::parse($milestone->blocked_since->format('Y-m-d'));

            return [
                'tone' => $light,
                'lead' => $light === self::CRIT ? 'Qué lo frena' : 'Qué espera',
                'text' => $milestone->blocked_reason,
                'who' => $milestone->blocked_who,
                'milestone' => $milestone->title,
                'since' => $since,
                'days' => $since === null ? null : max(0, (int) $since->diffInDays($today)),
                'target' => null,
            ];
        }

        $next = $milestones->first(fn (GestionIaMilestone $m) => $m->status !== GestionIaMilestone::STATUS_DONE);
        $base = ['tone' => self::GOOD, 'who' => null, 'since' => null, 'days' => null, 'target' => null];

        if ($milestones->isEmpty()) {
            return ['lead' => 'Sin hitos', 'text' => 'La oficina todavía no publicó sus hitos.', 'milestone' => null] + $base;
        }
        if ($next === null) {
            return ['lead' => 'Sin bloqueos', 'text' => 'Todos los hitos están hechos.', 'milestone' => null] + $base;
        }

        return [
            'lead' => 'Próximo hito',
            'text' => null,
            'milestone' => $next->title,
            'target' => $next->target === null ? null : CarbonImmutable::parse($next->target->format('Y-m-d')),
        ] + $base;
    }

    /**
     * One card per active office: its percent, light, main blocker, open kanban items (null without a known app), the
     * owner's pending tasks and the trend. Red first, then amber, then green; inside each, by name.
     *
     * @return Collection<int, array{project: GestionIaProject, milestones: Collection<int, GestionIaMilestone>, percent: int, light: string, blocker: array<string, mixed>, apps: Collection<int, TrackedApp>, kanban: ?int, tasks: int, trend: ?array{progress: int, weeks_ago: int}, series: list<int>}>
     */
    public static function overview(?CarbonImmutable $now = null): Collection
    {
        $now ??= CarbonImmutable::now();
        $projects = GestionIaProject::query()->active()->with('milestones')->orderBy('name')->orderBy('id')->get();
        if ($projects->isEmpty()) {
            return collect();
        }

        $appsByCode = self::appsByCode($projects);
        $openByApp = Correction::query()
            ->where('status', Correction::STATUS_PENDING)
            ->whereIn('app_id', $appsByCode->pluck('id')->all() ?: [0])
            ->selectRaw('app_id, count(*) as open_count')
            ->groupBy('app_id')
            ->pluck('open_count', 'app_id');
        $tasksByOffice = GestionIaTask::query()->pending()
            ->whereIn('office', $projects->pluck('office')->all())
            ->selectRaw('office, count(*) as task_count')
            ->groupBy('office')
            ->pluck('task_count', 'office');
        $trends = ProgressHistory::trend($projects->pluck('id')->all(), $now);
        $series = ProgressHistory::series($projects->pluck('id')->all(), $now);
        $today = $now->setTimezone(ProgressHistory::TIMEZONE)->startOfDay();

        return $projects->map(function (GestionIaProject $project) use ($appsByCode, $openByApp, $tasksByOffice, $trends, $series, $today) {
            $milestones = $project->milestones;
            $apps = self::appsOf($project, $appsByCode);

            return [
                'project' => $project,
                'milestones' => $milestones,
                'percent' => self::percent($milestones),
                'light' => self::light($milestones),
                'blocker' => self::blocker($milestones, $today),
                'apps' => $apps,
                'kanban' => $apps->isEmpty() ? null : (int) $apps->sum(fn (TrackedApp $app) => (int) ($openByApp[$app->id] ?? 0)),
                'tasks' => (int) ($tasksByOffice[$project->office] ?? 0),
                'trend' => $trends[$project->id] ?? null,
                'series' => $series[$project->id] ?? [],
            ];
        })->sortBy(fn (array $card) => [self::SEVERITY[$card['light']], mb_strtolower($card['project']->name), $card['project']->id])->values();
    }

    /**
     * The kanban summary of some apps: open items by stage and by kind, and the ones deployed in the last 30 days. Null
     * when the office has no known app.
     *
     * @param  Collection<int, TrackedApp>  $apps
     * @return array{open: int, stages: array<string, int>, kinds: array<string, int>, deployed: int, apps: list<array{app: TrackedApp, open: int}>}|null
     */
    public static function kanban(Collection $apps, ?CarbonImmutable $now = null): ?array
    {
        if ($apps->isEmpty()) {
            return null;
        }
        $now ??= CarbonImmutable::now();
        $ids = $apps->pluck('id')->all();

        $open = Correction::query()->where('status', Correction::STATUS_PENDING)->whereIn('app_id', $ids)
            ->selectRaw('app_id, stage, kind, count(*) as item_count')
            ->groupBy('app_id', 'stage', 'kind')
            ->get();

        $stages = [];
        foreach ([Correction::STAGE_NOT_STARTED, Correction::STAGE_STARTED, Correction::STAGE_IN_REVIEW] as $stage) {
            $stages[$stage] = (int) $open->where('stage', $stage)->sum('item_count');
        }
        $kinds = [];
        foreach (array_keys(Correction::KINDS) as $kind) {
            $kinds[$kind] = (int) $open->where('kind', $kind)->sum('item_count');
        }

        return [
            'open' => (int) $open->sum('item_count'),
            'stages' => $stages,
            'kinds' => $kinds,
            'deployed' => Correction::query()->where('status', Correction::STATUS_DONE)->whereIn('app_id', $ids)
                ->where('completed_at', '>=', $now->subDays(self::DEPLOYED_DAYS))->count(),
            'apps' => $apps->map(fn (TrackedApp $app) => [
                'app' => $app,
                'open' => (int) $open->where('app_id', $app->id)->sum('item_count'),
            ])->values()->all(),
        ];
    }

    /**
     * The known apps of one office, in code order.
     *
     * @return Collection<int, TrackedApp>
     */
    public static function apps(GestionIaProject $project): Collection
    {
        return self::appsOf($project, self::appsByCode(collect([$project])));
    }

    /**
     * Every known app the offices name, keyed by upper-case code.
     *
     * @param  Collection<int, GestionIaProject>  $projects
     * @return Collection<string, TrackedApp>
     */
    private static function appsByCode(Collection $projects): Collection
    {
        $codes = GestionIaProject::normalizedCodes($projects->flatMap(fn (GestionIaProject $project) => $project->apps ?? []));

        return $codes === []
            ? collect()
            : TrackedApp::query()->whereIn('code', $codes)->orderBy('code')->get(['id', 'code', 'name'])
                ->keyBy(fn (TrackedApp $app) => strtoupper((string) $app->code));
    }

    /**
     * @param  Collection<string, TrackedApp>  $appsByCode
     * @return Collection<int, TrackedApp>
     */
    private static function appsOf(GestionIaProject $project, Collection $appsByCode): Collection
    {
        return collect(GestionIaProject::normalizedCodes($project->apps ?? []))
            ->map(fn (string $code) => $appsByCode->get($code))
            ->filter()
            ->sortBy(fn (TrackedApp $app) => strtoupper((string) $app->code))
            ->values();
    }
}
