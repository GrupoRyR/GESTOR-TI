<?php

namespace App\Support\GestionIa;

use App\Models\GestionIaTask;
use App\Models\GestionIaToken;
use App\Support\Audit\AuditRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The bridge's side of «Mis pendientes» (G4b, contract 1.3): the hub publishes the owner's to-dos and takes back the
 * owner's «Hecho» marks. The hub is the source of truth; the Tracker only keeps the copy and the marks.
 *
 * Publish (an upsert by the hub's id, the whole body in one transaction, existing rows locked first):
 * - a new task is created as sent; one sent as done is closed by the hub (`done_by` hub, `done_at` now);
 * - a pending task sent as pending takes the new fields; equal fields write nothing, so `updated_at` stays;
 * - a pending task sent as done is closed by the hub;
 * - a done task (by the hub or the Tracker) stays exactly as it is, whatever the hub sends;
 * - a task the hub stops sending is never deleted: it stays until the hub sends it as done.
 *
 * The locks matter on MariaDB: the owner's «Hecho» (GestionIaTask::markDoneByTracker, a conditional UPDATE) waits for
 * the publish to commit and then sees the hub's state, so neither side overwrites the other and no mark is lost.
 *
 * The audit entries carry counts only, never a task's texts: the activity screen is seen by every Admin. A call that
 * changes nothing writes no entry, so a hub that syncs often does not flood the log.
 */
final class TaskBoard
{
    /** The most marks one list carries, oldest first, and the most ids one confirmation may name. */
    public const MAX_MARKS = 200;

    /** Attempts of a publish that lost a race to create the same new task (a unique-key hit). */
    private const ATTEMPTS = 2;

    /** Attempts of one transaction when the database reports a deadlock or a lock wait timeout. */
    private const DEADLOCK_ATTEMPTS = 3;

    /**
     * @param  list<array{id: string, office: string, title: string, level: int, minutes: int, unblocks: ?string, steps: list<string>, why: ?string, status: string}>  $tasks
     * @return array{created: int, updated: int, done: int, unchanged: int}
     */
    public static function publish(array $tasks, GestionIaToken $token): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => self::apply($tasks, $token), self::DEADLOCK_ATTEMPTS);
            } catch (UniqueConstraintViolationException $e) {
                // Another publish created one of these tasks at the same instant: the next attempt sees and locks it.
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * The owner's «Hecho» on one task (GestionIaTask::markDoneByTracker) and, when it really closed the task, a `marks`
     * change event for the hub (contract 1.5), both in one transaction. Returns whether this call closed it.
     */
    public static function markDone(GestionIaTask $task): bool
    {
        return DB::transaction(function () use ($task): bool {
            $closed = $task->markDoneByTracker();

            if ($closed) {
                BridgeEvents::record(BridgeEvents::MARKS);
            }

            return $closed;
        });
    }

    /**
     * The owner's «Hecho» marks the hub has not taken yet, oldest first.
     *
     * @return list<array{id: string, done_at: ?string}>
     */
    public static function marks(): array
    {
        return self::untakenMarks()
            ->orderBy('done_at')->orderBy('id')
            ->limit(self::MAX_MARKS)
            ->get(['external_id', 'done_at'])
            ->map(fn (GestionIaTask $task) => [
                'id' => (string) $task->external_id,
                'done_at' => $task->done_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ])->values()->all();
    }

    /**
     * The hub took these marks: `taken_at` is set on the ones not taken yet. Unknown ids, tasks the hub closed and pending
     * tasks are ignored, and a mark taken before is not counted again. Returns how many were taken now.
     *
     * @param  list<string>  $ids
     */
    public static function take(array $ids, GestionIaToken $token): int
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return 0;
        }

        return DB::transaction(function () use ($ids, $token): int {
            $taken = self::untakenMarks()->whereIn('external_id', $ids)->update(['taken_at' => now()]);

            if ($taken > 0) {
                AuditRecorder::record($token, null, 'task_marks_taken', [], ['taken' => $taken]);
            }

            return $taken;
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * @param  list<array{id: string, office: string, title: string, level: int, minutes: int, unblocks: ?string, steps: list<string>, why: ?string, status: string}>  $tasks
     * @return array{created: int, updated: int, done: int, unchanged: int}
     */
    private static function apply(array $tasks, GestionIaToken $token): array
    {
        $counts = ['created' => 0, 'updated' => 0, 'done' => 0, 'unchanged' => 0];
        if ($tasks === []) {
            return $counts;
        }

        $existing = GestionIaTask::query()
            ->whereIn('external_id', array_column($tasks, 'id'))
            ->lockForUpdate()
            ->get()
            ->keyBy('external_id');

        foreach ($tasks as $sent) {
            $task = $existing->get($sent['id']);
            $counts[self::upsert($task instanceof GestionIaTask ? $task : null, $sent)]++;
        }

        if ($counts['created'] + $counts['updated'] + $counts['done'] > 0) {
            AuditRecorder::record($token, null, 'tasks_published', [], $counts);
        }

        return $counts;
    }

    /**
     * @param  array{id: string, office: string, title: string, level: int, minutes: int, unblocks: ?string, steps: list<string>, why: ?string, status: string}  $sent
     * @return 'created'|'updated'|'done'|'unchanged'
     */
    private static function upsert(?GestionIaTask $task, array $sent): string
    {
        if ($task === null) {
            $task = new GestionIaTask;
            $task->external_id = $sent['id'];
            self::fill($task, $sent);
            $task->status = GestionIaTask::STATUS_PENDING;
            if ($sent['status'] === GestionIaTask::STATUS_DONE) {
                self::closeByHub($task);
            }
            $task->save();

            return 'created';
        }

        if ($task->isDone()) {
            return 'unchanged';
        }

        if ($sent['status'] === GestionIaTask::STATUS_DONE) {
            self::closeByHub($task);
            $task->save();

            return 'done';
        }

        self::fill($task, $sent);
        if (! $task->isDirty()) {
            return 'unchanged';
        }
        $task->save();

        return 'updated';
    }

    /** @param  array{office: string, title: string, level: int, minutes: int, unblocks: ?string, steps: list<string>, why: ?string}  $sent */
    private static function fill(GestionIaTask $task, array $sent): void
    {
        $task->office = $sent['office'];
        $task->title = $sent['title'];
        $task->level = $sent['level'];
        $task->minutes = $sent['minutes'];
        $task->unblocks = $sent['unblocks'];
        $task->steps = $sent['steps'];
        $task->why = $sent['why'];
    }

    private static function closeByHub(GestionIaTask $task): void
    {
        $task->status = GestionIaTask::STATUS_DONE;
        $task->done_by = GestionIaTask::DONE_BY_HUB;
        $task->done_at = now();
    }

    /** @return Builder<GestionIaTask> */
    private static function untakenMarks(): Builder
    {
        return GestionIaTask::query()
            ->where('status', GestionIaTask::STATUS_DONE)
            ->where('done_by', GestionIaTask::DONE_BY_TRACKER)
            ->whereNull('taken_at');
    }
}
