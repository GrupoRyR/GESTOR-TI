<?php

namespace App\Actions;

use App\Enums\PriorityTier;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The only code path that writes priority_rank and priority_tier.
 *
 * priority_rank is unique, so moving an app to a rank leaves that rank free:
 * - Moving down (the app already holds a smaller rank): the apps in
 *   (old rank, target] each move up by one, in ascending order. This always
 *   fits, so a full list can be reordered.
 * - Moving up, or ranking an unranked app: the contiguous run of apps that
 *   starts at the target moves down by one, in descending order, stopping at
 *   the first free rank. If the run would go past MAX_RANK the call fails and
 *   nothing changes.
 * Every update touches one row at a time so the unique index never sees a
 * transient duplicate.
 *
 * Those shifts are query-builder updates, which fire no model events, so each
 * shifted app gets its own `updated` audit entry here (old rank -> new rank).
 * The moved app's own change is recorded by its observer. All of it is
 * attributed to the actor passed to handle() and shares the transaction.
 */
class SetAppPriority
{
    public const MIN_RANK = 1;

    public const MAX_RANK = 20;

    /** Attempts for the transaction when the database reports a deadlock. */
    private const DEADLOCK_ATTEMPTS = 3;

    /**
     * @throws AuthorizationException when the actor may not set priority
     * @throws ValidationException when the rank is out of range or the shift would leave the list
     */
    public function handle(User $actor, TrackedApp $app, ?int $rank, ?PriorityTier $tier): TrackedApp
    {
        Gate::forUser($actor)->authorize('setPriority', $app);

        if ($rank !== null && ($rank < self::MIN_RANK || $rank > self::MAX_RANK)) {
            throw ValidationException::withMessages([
                'priority_rank' => 'La prioridad debe estar entre '.self::MIN_RANK.' y '.self::MAX_RANK.'.',
            ]);
        }

        $stored = AuditContext::using(AuditContext::channel(), $actor, fn () => DB::transaction(function () use ($app, $rank, $tier) {
            // Work on a locked copy of the stored row, not on the caller's possibly stale model.
            $locked = TrackedApp::query()->lockForUpdate()->findOrFail($app->getKey());

            if ($rank !== null && $locked->priority_rank !== $rank) {
                $this->makeRoomAt($locked, $rank);
            }

            $locked->priority_rank = $rank;
            $locked->priority_tier = $tier;
            $locked->save();

            return $locked;
        }, self::DEADLOCK_ATTEMPTS));

        // Hand the caller's model back in sync with what was stored.
        $app->setRawAttributes($stored->getAttributes(), true);

        return $app;
    }

    /**
     * Leave $rank free for $app. The app's own rank is released first so the
     * unique index never sees two holders.
     */
    private function makeRoomAt(TrackedApp $app, int $rank): void
    {
        $old = $app->priority_rank;

        TrackedApp::query()->whereKey($app->getKey())->update(['priority_rank' => null]);

        if ($old !== null && $old < $rank) {
            $this->pullUp($old, $rank);

            return;
        }

        $this->pushDown($rank);
    }

    /** Apps holding ranks in ($from, $to] each move up by one, lowest first. */
    private function pullUp(int $from, int $to): void
    {
        $holders = TrackedApp::query()
            ->whereBetween('priority_rank', [$from + 1, $to])
            ->lockForUpdate()
            ->get(['id', 'priority_rank'])
            ->keyBy('priority_rank');

        for ($current = $from + 1; $current <= $to; $current++) {
            TrackedApp::query()->where('priority_rank', $current)->update(['priority_rank' => $current - 1]);
            $this->recordShift($holders->get($current), $current, $current - 1);
        }
    }

    /** The contiguous run of ranks starting at $rank moves down by one, highest first. */
    private function pushDown(int $rank): void
    {
        $holders = TrackedApp::query()
            ->where('priority_rank', '>=', $rank)
            ->lockForUpdate()
            ->get(['id', 'priority_rank'])
            ->keyBy('priority_rank');
        $taken = $holders->keys()->map(fn ($r) => (int) $r)->all();

        $run = [];
        for ($next = $rank; in_array($next, $taken, true); $next++) {
            $run[] = $next;
        }

        if ($run !== [] && end($run) + 1 > self::MAX_RANK) {
            // The transaction rolls back, restoring the app's own rank.
            throw ValidationException::withMessages([
                'priority_rank' => 'No hay espacio: la lista llega al puesto '.self::MAX_RANK.'. Libera un puesto antes de insertar aquí.',
            ]);
        }

        foreach (array_reverse($run) as $current) {
            TrackedApp::query()->where('priority_rank', $current)->update(['priority_rank' => $current + 1]);
            $this->recordShift($holders->get($current), $current, $current + 1);
        }
    }

    /**
     * One audit entry for an app whose rank moved without a model event. The `shift` flag marks it as a
     * side effect of moving another app, so the daily digest can fold a whole reorder into one line;
     * the timeline ignores that key.
     */
    private function recordShift(?TrackedApp $shifted, int $from, int $to): void
    {
        if ($shifted !== null) {
            AuditRecorder::record($shifted, $shifted->getKey(), 'updated', ['priority_rank' => $from], ['priority_rank' => $to, 'shift' => true]);
        }
    }
}
