<?php

namespace App\Support\GestionIa;

use App\Models\GestionIaMilestone;
use App\Models\GestionIaProject;
use App\Models\GestionIaTask;
use App\Models\GestionIaToken;
use App\Models\TrackedApp;
use App\Support\Audit\AuditRecorder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The bridge's side of the progress board (G6a, contract 1.4): the hub publishes every office's progress in one body.
 * The hub is the source of truth; the Tracker keeps the copy and never edits it.
 *
 * Publish (the whole body in one transaction, existing rows locked first):
 * - an office is upserted by `office`, a milestone by its office and `id`; equal fields write nothing, so `updated_at`
 *   stays and the same body twice changes nothing;
 * - an office or a milestone the hub stops sending is archived (`archived_at` now), never deleted; one sent again is
 *   restored with the sent fields;
 * - the milestones of an archived office keep their own state, so the office comes back as it left.
 *
 * Read (steps, stepsOf): a step whose `pendiente` names one of the owner's tasks (contract 1.3) shows as done when the
 * hub sent it done OR that task is done, by the hub (`PUT /tasks`) or by the owner's «Hecho» in the Tracker. The stored
 * step is never rewritten.
 *
 * The audit entries carry counts only, never a text: the activity screen is seen by every Admin. A call that changes
 * nothing writes no entry, so a hub that syncs often does not flood the log.
 */
final class ProjectBoard
{
    /** Attempts of a publish that lost a race to create the same new office or milestone (a unique-key hit). */
    private const ATTEMPTS = 2;

    /** Attempts of one transaction when the database reports a deadlock or a lock wait timeout. */
    private const DEADLOCK_ATTEMPTS = 3;

    private const COUNTS = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'archived' => 0, 'restored' => 0];

    /**
     * @param  list<array{office: string, name: string, apps: list<string>, summary: string, updated: string, milestones: list<array{id: string, title: string, status: string, progress: int, target: ?string, blocked_by: ?array{kind: string, who: string, reason: string, since: string}, steps: list<array{title: string, owner: string, status: string, pendiente: ?string}>}>}>  $offices
     * @return array{offices: array<string, int>, milestones: array<string, int>, unknown_apps: list<string>}
     */
    public static function publish(array $offices, GestionIaToken $token): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $counts = DB::transaction(fn () => self::apply($offices, $token), self::DEADLOCK_ATTEMPTS);

                return $counts + ['unknown_apps' => self::unknownApps($offices)];
            } catch (UniqueConstraintViolationException $e) {
                // Another publish created one of these rows at the same instant: the next attempt sees and locks it.
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * The steps of one milestone as the board shows them.
     *
     * @return list<array{title: string, owner: string, status: string, sent_status: string, pendiente: ?string, task_status: ?string}>
     */
    public static function steps(GestionIaMilestone $milestone): array
    {
        return self::stepsOf(collect([$milestone]))[$milestone->id] ?? [];
    }

    /**
     * The steps of many milestones, keyed by milestone id, with their linked tasks read in one query.
     *
     * - `status` is `done` when the hub sent the step done or its linked task is done; otherwise as sent.
     * - `sent_status` is the step's status as the hub sent it.
     * - `task_status` is the linked task's status, or null when the step names no task or the task has not arrived yet.
     *
     * @param  iterable<GestionIaMilestone>  $milestones
     * @return array<int, list<array{title: string, owner: string, status: string, sent_status: string, pendiente: ?string, task_status: ?string}>>
     */
    public static function stepsOf(iterable $milestones): array
    {
        $milestones = collect($milestones);
        $ids = $milestones->flatMap(fn (GestionIaMilestone $milestone) => array_column($milestone->steps ?? [], 'pendiente'))
            ->filter(fn (mixed $id) => is_string($id) && $id !== '')
            ->unique()->values()->all();

        /** @var Collection<string, string> $tasks */
        $tasks = $ids === [] ? collect() : GestionIaTask::query()->whereIn('external_id', $ids)->pluck('status', 'external_id');

        return $milestones->mapWithKeys(fn (GestionIaMilestone $milestone) => [
            $milestone->id => array_map(function (array $step) use ($tasks): array {
                $pendiente = $step['pendiente'] ?? null;
                $task = is_string($pendiente) ? $tasks->get($pendiente) : null;
                $done = $step['status'] === GestionIaMilestone::STEP_DONE || $task === GestionIaTask::STATUS_DONE;

                return [
                    'title' => (string) $step['title'],
                    'owner' => (string) $step['owner'],
                    'status' => $done ? GestionIaMilestone::STEP_DONE : (string) $step['status'],
                    'sent_status' => (string) $step['status'],
                    'pendiente' => $pendiente,
                    'task_status' => $task,
                ];
            }, array_values($milestone->steps ?? [])),
        ])->all();
    }

    /**
     * @param  list<array<string, mixed>>  $offices
     * @return array{offices: array<string, int>, milestones: array<string, int>}
     */
    private static function apply(array $offices, GestionIaToken $token): array
    {
        $counts = ['offices' => self::COUNTS, 'milestones' => self::COUNTS];
        $now = now();

        // Every office is locked: the ones the hub stops sending are archived in this same transaction.
        $projects = GestionIaProject::query()->lockForUpdate()->get()->keyBy('office');
        $milestones = GestionIaMilestone::query()->lockForUpdate()->get()->groupBy('project_id');

        foreach ($offices as $sent) {
            $project = $projects->get($sent['office']);
            $project = $project instanceof GestionIaProject ? $project : null;
            [$project, $result] = self::upsertProject($project, $sent);
            $counts['offices'][$result]++;

            $existing = $milestones->get($project->id, collect())->keyBy('external_id');
            $sentIds = [];
            foreach ($sent['milestones'] as $position => $milestone) {
                $sentIds[$milestone['id']] = true;
                $row = $existing->get($milestone['id']);
                $counts['milestones'][self::upsertMilestone($project, $row instanceof GestionIaMilestone ? $row : null, $milestone, $position)]++;
            }

            foreach ($existing as $id => $row) {
                if (! isset($sentIds[$id]) && $row->archived_at === null) {
                    $row->archived_at = $now;
                    $row->save();
                    $counts['milestones']['archived']++;
                }
            }
        }

        $sentOffices = array_flip(array_column($offices, 'office'));
        foreach ($projects as $office => $project) {
            if (! isset($sentOffices[$office]) && $project->archived_at === null) {
                $project->archived_at = $now;
                $project->save();
                $counts['offices']['archived']++;
            }
        }

        $changes = [];
        foreach (['offices', 'milestones'] as $kind) {
            foreach (['created', 'updated', 'archived', 'restored'] as $what) {
                $changes["{$kind}_{$what}"] = $counts[$kind][$what];
            }
        }
        if (array_sum($changes) > 0) {
            AuditRecorder::record($token, null, 'projects_published', [], $changes);
        }

        return $counts;
    }

    /**
     * @param  array{office: string, name: string, apps: list<string>, summary: string, updated: string}  $sent
     * @return array{0: GestionIaProject, 1: 'created'|'updated'|'unchanged'|'restored'}
     */
    private static function upsertProject(?GestionIaProject $project, array $sent): array
    {
        $created = $project === null;
        $project ??= new GestionIaProject;
        $restored = ! $created && $project->archived_at !== null;

        $project->office = $sent['office'];
        $project->name = $sent['name'];
        $project->apps = $sent['apps'];
        $project->summary = $sent['summary'];
        $project->updated_on = $sent['updated'];
        $project->archived_at = null;

        if (! $project->isDirty()) {
            return [$project, 'unchanged'];
        }
        $project->save();

        return [$project, $created ? 'created' : ($restored ? 'restored' : 'updated')];
    }

    /**
     * @param  array{id: string, title: string, status: string, progress: int, target: ?string, blocked_by: ?array{kind: string, who: string, reason: string, since: string}, steps: list<array{title: string, owner: string, status: string, pendiente: ?string}>}  $sent
     * @return 'created'|'updated'|'unchanged'|'restored'
     */
    private static function upsertMilestone(GestionIaProject $project, ?GestionIaMilestone $milestone, array $sent, int $position): string
    {
        $created = $milestone === null;
        $milestone ??= new GestionIaMilestone;
        $restored = ! $created && $milestone->archived_at !== null;
        $blocked = $sent['blocked_by'];

        $milestone->project_id = $project->id;
        $milestone->external_id = $sent['id'];
        $milestone->position = $position;
        $milestone->title = $sent['title'];
        $milestone->status = $sent['status'];
        $milestone->progress = $sent['progress'];
        $milestone->target = $sent['target'];
        $milestone->blocked_kind = $blocked['kind'] ?? null;
        $milestone->blocked_who = $blocked['who'] ?? null;
        $milestone->blocked_reason = $blocked['reason'] ?? null;
        $milestone->blocked_since = $blocked['since'] ?? null;
        $milestone->steps = $sent['steps'];
        $milestone->archived_at = null;

        if (! $milestone->isDirty()) {
            return 'unchanged';
        }
        $milestone->save();

        return $created ? 'created' : ($restored ? 'restored' : 'updated');
    }

    /**
     * The app codes of the body that match no tracked app, upper-cased, once each, in their first order. They are the
     * hub's own codes, so the answer repeats nothing the hub did not send.
     *
     * @param  list<array{apps: list<string>}>  $offices
     * @return list<string>
     */
    private static function unknownApps(array $offices): array
    {
        $codes = GestionIaProject::normalizedCodes(array_merge(...array_map(fn (array $office) => $office['apps'], $offices ?: [['apps' => []]])));
        if ($codes === []) {
            return [];
        }

        $known = TrackedApp::query()->whereIn('code', $codes)->pluck('code')->map(fn (string $code) => strtoupper($code))->all();

        return array_values(array_diff($codes, $known));
    }
}
