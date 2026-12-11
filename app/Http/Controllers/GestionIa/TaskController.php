<?php

namespace App\Http\Controllers\GestionIa;

use App\Http\Controllers\Controller;
use App\Models\GestionIaTask;
use App\Support\GestionIa\TaskBoard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * G4b «Mis pendientes»: the owner's manual to-dos per project, copied from the hub, and their «Hecho».
 *
 * Only the owner gets here: EnsureGestionIaOwner answers 404 to everyone else before `auth`. Reading changes nothing.
 * Order: pending tasks grouped by office; inside a group by level, then minutes, then external id; the groups by their
 * easiest task (its level, then its minutes), then office name.
 */
class TaskController extends Controller
{
    public function index(): View
    {
        /** @var Collection<int, GestionIaTask> $tasks */
        $tasks = GestionIaTask::query()->pending()
            ->orderBy('level')->orderBy('minutes')->orderBy('external_id')
            ->get(['id', 'external_id', 'office', 'title', 'level', 'minutes', 'unblocks', 'steps', 'why']);

        $groups = $tasks->groupBy('office')
            ->sortBy(fn (Collection $group, string $office) => [$group->first()->level, $group->first()->minutes, $office])
            ->map(fn (Collection $group, string $office) => ['office' => $office, 'tasks' => $group->values()])
            ->values();

        return view('gestion-ia.tasks', [
            'groups' => $groups,
            'total' => $tasks->count(),
        ]);
    }

    /**
     * «Hecho» on one task: done now, by the Tracker, audited. A task already done changes nothing (a second tap, or the
     * hub closed it first); an unknown id is 404. It cannot be undone from the Tracker. A real close is a `marks` change
     * event for the hub (contract 1.5), written with it (TaskBoard::markDone).
     */
    public function done(string $taskId): RedirectResponse
    {
        $task = GestionIaTask::query()->findOrFail((int) $taskId);

        // Audited as this signed-in user on the web channel (AuditContext defaults).
        $closed = TaskBoard::markDone($task);

        return redirect()->route('gestion-ia.tasks.index')->with('status', $closed
            ? 'Tarea marcada como hecha. El centro la recogerá en su próxima sincronización.'
            : 'Esa tarea ya estaba hecha.');
    }
}
