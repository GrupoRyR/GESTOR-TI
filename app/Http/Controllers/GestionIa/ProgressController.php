<?php

namespace App\Http\Controllers\GestionIa;

use App\Http\Controllers\Controller;
use App\Models\GestionIaProject;
use App\Models\GestionIaTask;
use App\Support\GestionIa\ProgressBoard;
use App\Support\GestionIa\ProgressHistory;
use App\Support\GestionIa\ProjectBoard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * G6b «Progreso»: the progress board's screens, read only, for whoever passes the existing `view-gestion-ia` gate
 * (Admin and Gerencia). No new role, permission or way in. The route group checks the gate; it is checked again here so
 * a route moved by mistake stays closed.
 *
 * - index: one card per active office (ProgressBoard::overview).
 * - show: one office, addressed by the hub's office id; an unknown or archived office is a 404.
 * - present: the clean view in business language, to present on a screen.
 *
 * The owner's tasks are counted for every viewer; their titles and the links to «Mis pendientes» only for the owner
 * (gate `own-gestion-ia-tasks`), the one account that screen exists for. Reading writes nothing.
 */
class ProgressController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('view-gestion-ia');

        $cards = ProgressBoard::overview();

        return view('gestion-ia.progress', [
            'cards' => $cards,
            'tally' => $cards->countBy('light')->all(),
            'isOwner' => $request->user()?->can('own-gestion-ia-tasks') ?? false,
        ]);
    }

    public function show(Request $request, string $office): View
    {
        Gate::authorize('view-gestion-ia');

        $project = GestionIaProject::query()->active()->where('office', $office)->with('milestones')->firstOrFail();
        $isOwner = $request->user()?->can('own-gestion-ia-tasks') ?? false;
        $milestones = $project->milestones;
        $stepsByMilestone = ProjectBoard::stepsOf($milestones);

        // The ids of the owner's tasks the steps link to, only for the owner (the links lead to «Mis pendientes»).
        $linked = collect($stepsByMilestone)->flatten(1)->pluck('pendiente')->filter(fn ($id) => is_string($id) && $id !== '')->unique()->values()->all();
        $taskIds = $isOwner && $linked !== []
            ? GestionIaTask::query()->pending()->whereIn('external_id', $linked)->pluck('id', 'external_id')->all()
            : [];

        return view('gestion-ia.progress-project', [
            'project' => $project,
            'milestones' => $milestones,
            'stepsByMilestone' => $stepsByMilestone,
            'percent' => ProgressBoard::percent($milestones),
            'light' => ProgressBoard::light($milestones),
            'trend' => ProgressHistory::trend([$project->id])[$project->id] ?? null,
            'kanban' => ProgressBoard::kanban(ProgressBoard::apps($project)),
            'tasks' => $project->pendingTasks()->get(['id', 'office', 'title', 'level', 'minutes']),
            'taskIds' => $taskIds,
            'officeNames' => GestionIaProject::query()->pluck('name', 'office')->all(),
            'isOwner' => $isOwner,
        ]);
    }

    public function present(): View
    {
        Gate::authorize('view-gestion-ia');

        $now = CarbonImmutable::now();
        // Business order: what advances first, then what waits, then what is stopped; the most advanced first inside each.
        $order = [ProgressBoard::GOOD => 0, ProgressBoard::WARN => 1, ProgressBoard::CRIT => 2];
        $cards = ProgressBoard::overview($now)
            ->sortBy(fn (array $card) => [$order[$card['light']], -$card['percent'], mb_strtolower($card['project']->name)])
            ->values();

        $before = $cards->pluck('trend')->filter();

        return view('gestion-ia.progress-present', [
            'cards' => $cards,
            'tally' => $cards->countBy('light')->all(),
            'now' => $now,
            'average' => $cards->isEmpty() ? 0 : (int) round($cards->avg('percent')),
            // Last week's average over the offices that have one, and how far back the newest of them is.
            'averageBefore' => $before->isEmpty() ? null : [
                'progress' => (int) round($before->avg('progress')),
                'weeks_ago' => (int) $before->min('weeks_ago'),
            ],
        ]);
    }
}
