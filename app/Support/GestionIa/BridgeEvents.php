<?php

namespace App\Support\GestionIa;

use App\Models\GestionIaBridgeEvent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The append-only change events of contract 1.5 (T2): what `GET /api/v1/gestion-ia/bridge/changes` counts so the hub runs
 * its bridges only when something changed.
 *
 * - `marks`: the owner marks a task «Hecho» in the Tracker (TaskBoard::markDone).
 * - `requests`: a request moves, by anyone but the bridge (RequestFlow::move). The bridge's own moves write nothing: the
 *   hub made them and already knows, and an event would wake it for its own work (a loop).
 * - `answers`: the requester writes in a request's thread (RequestDesk::message, requester side).
 * - `checks`: a deployment check fails («No funciona») or an admin puts it back to pending (VerifyCheck).
 *
 * record() is called inside the change's own transaction, so the event commits or rolls back with it. Counting a change
 * twice is harmless (the hub's bridges are idempotent); missing one is not, which is why every move but the bridge's
 * writes an event even when the hub may not need it.
 */
final class BridgeEvents
{
    public const MARKS = 'marks';

    public const REQUESTS = 'requests';

    public const ANSWERS = 'answers';

    public const CHECKS = 'checks';

    /** @var list<string> the order of the counts in the answer */
    public const TYPES = [self::MARKS, self::REQUESTS, self::ANSWERS, self::CHECKS];

    /** Days an event is kept; the pruning keeps the newest event whatever its age. */
    public const RETENTION_DAYS = 30;

    /**
     * Writes one event of this type, in the caller's transaction (if any).
     *
     * Invariant: call it as late as possible in the transaction, after the change itself, with no slow work after it
     * (no HTTP, file or mail rendering, no long query). The change feed counts an event once it is
     * BridgeChanges::SETTLE_SECONDS old; a transaction that stays open longer than that after writing its event could
     * commit after a newer event was already counted, and the hub would miss it until its next reset.
     */
    public static function record(string $type): void
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Unknown bridge event type \"{$type}\".");
        }

        DB::table('gestion_ia_bridge_events')->insert(['type' => $type, 'created_at' => now()]);
    }

    /** Days an event is kept (config `gestion_ia.bridge_changes.retention_days`, at least 1, default 30). */
    public static function retentionDays(): int
    {
        $days = config('gestion_ia.bridge_changes.retention_days', self::RETENTION_DAYS);

        return is_int($days) && $days >= 1 ? $days : self::RETENTION_DAYS;
    }

    /**
     * Deletes the events older than the retention, except the newest event of the table: it anchors the cursor, so the
     * cursor never goes back even after a month without changes.
     *
     * @return int the rows deleted
     */
    public static function prune(): int
    {
        $newest = GestionIaBridgeEvent::query()->max('id');
        if ($newest === null) {
            return 0;
        }

        return GestionIaBridgeEvent::query()
            ->where('created_at', '<', now()->subDays(self::retentionDays()))
            ->where('id', '<', (int) $newest)
            ->delete();
    }
}
