<?php

namespace App\Support\GestionIa;

use App\Models\GestionIaBridgeEvent;

/**
 * What `GET /api/v1/gestion-ia/bridge/changes` answers (contract 1.5): the counts of each change type since the hub's
 * cursor, and the new cursor. Counts only: never a text, name, e-mail, ref or id of a change.
 *
 * The cursor is opaque to the hub; inside it is the id of a `gestion_ia_bridge_events` row, never a date:
 *
 * - The current cursor is the newest event that is at least SETTLE_SECONDS old. A transaction that wrote its event a
 *   moment before a quicker one, and commits after it, is then not skipped: the cursor never passes an event younger than
 *   the settle time. While no event is that old, the cursor is just below the oldest event kept (0 for an empty table).
 * - No `after`: the current cursor with `reset: true` and zero counts (the hub runs every bridge once).
 * - A valid `after`: the events with `after < id <= cursor`, by type, each capped at MAX_COUNT.
 * - `after` malformed, unknown (no event has that id), ahead of the current cursor, or below the oldest event kept (its
 *   events were pruned): `reset: true` with the current cursor and zero counts.
 *
 * Cost: primary-key lookups and one range count over the events since the cursor, which the hub keeps close to the newest.
 */
final class BridgeChanges
{
    /** Seconds an event waits before it counts (config `gestion_ia.bridge_changes.settle_seconds`). */
    public const SETTLE_SECONDS = 10;

    /** The most a count says: a long outage stays cheap, and the hub runs that bridge anyway. */
    public const MAX_COUNT = 1000;

    /** Digits only, no leading zero, at most 18 digits (fits a signed 64-bit id). */
    private const CURSOR_PATTERN = '/^(0|[1-9][0-9]{0,17})$/';

    /**
     * @return array{cursor: string, reset: bool, changes: array<string, int>}
     */
    public static function since(mixed $after): array
    {
        $current = self::current();

        if (! is_string($after) || preg_match(self::CURSOR_PATTERN, $after) !== 1) {
            return self::answer($current, true);
        }

        $after = (int) $after;
        if ($after === $current) {
            return self::answer($current, false);
        }

        if ($after > $current || ! self::isKnown($after)) {
            return self::answer($current, true);
        }

        $counts = GestionIaBridgeEvent::query()
            ->where('id', '>', $after)
            ->where('id', '<=', $current)
            ->groupBy('type')
            ->selectRaw('type, count(*) as total')
            ->pluck('total', 'type')
            ->all();

        return self::answer($current, false, $counts);
    }

    /** The current cursor, as a number. */
    public static function current(): int
    {
        $settled = GestionIaBridgeEvent::query()
            ->where('created_at', '<=', now()->subSeconds(self::settleSeconds()))
            ->orderByDesc('id')
            ->value('id');

        if ($settled !== null) {
            return (int) $settled;
        }

        $oldest = GestionIaBridgeEvent::query()->min('id');

        return $oldest === null ? 0 : (int) $oldest - 1;
    }

    /** A cursor the server could have handed out and whose events are all still kept. */
    private static function isKnown(int $after): bool
    {
        $oldest = GestionIaBridgeEvent::query()->min('id');
        $anchor = $oldest === null ? 0 : (int) $oldest - 1;

        if ($after < $anchor) {
            return false;
        }

        return $after === $anchor || GestionIaBridgeEvent::query()->whereKey($after)->exists();
    }

    private static function settleSeconds(): int
    {
        $seconds = config('gestion_ia.bridge_changes.settle_seconds', self::SETTLE_SECONDS);

        return is_int($seconds) && $seconds >= 0 ? $seconds : self::SETTLE_SECONDS;
    }

    /**
     * @param  array<string, int|string>  $counts  by type
     * @return array{cursor: string, reset: bool, changes: array<string, int>}
     */
    private static function answer(int $cursor, bool $reset, array $counts = []): array
    {
        $changes = [];
        foreach (BridgeEvents::TYPES as $type) {
            $changes[$type] = min(self::MAX_COUNT, (int) ($counts[$type] ?? 0));
        }

        return ['cursor' => (string) $cursor, 'reset' => $reset, 'changes' => $changes];
    }
}
