<?php

namespace App\Mail\Digest;

use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\DigestRun;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The slice of audit_log one digest covers: the ids above the watermark, up to the newest row
 * that is already old enough.
 *
 * The watermark is an id (MAX(to_audit_id) of digest_runs, 0 before the first digest), never a
 * timestamp: created_at is stamped when a row is inserted but the row only becomes visible at commit,
 * so a slower transaction can commit a row older than the last boundary.
 *
 * The lag guards the remaining gap. With MariaDB auto-increment, a transaction that took id 41 can
 * commit after another that took id 42. If the digest ran between the two commits it would take 42,
 * move the watermark past 41, and 41 would never be reported. Ignoring rows younger than the lag
 * (60 seconds by default) means 42 is not a candidate until 41 has had that long to commit. This makes
 * a skipped row very unlikely, not impossible: a transaction open for longer than the lag can still lose its row.
 *
 * Only entries about apps and comments are reported. Administration entries (identities, tenants; no app) share
 * the table but are not part of the digest: they are excluded here, in the ids query as well as in the entries query,
 * so they never count, never fill the cap and never produce an empty "change".
 *
 * The window never holds more than digest.max_entries entries: `upper` is the id of the last one that fits.
 * What is left over (`remaining`) goes out in the following digests, so memory stays bounded even for the
 * first digest on a very long log.
 */
final class DigestWindow
{
    /**
     * @param  Collection<int, AuditEntry>  $entries  ascending by id, with `user` loaded
     * @param  int  $remaining  eligible entries beyond this window (the backlog the cap left for the next digest)
     */
    private function __construct(
        public readonly int $lower,
        public readonly int $first,
        public readonly int $upper,
        public readonly Collection $entries,
        public readonly int $remaining = 0,
    ) {}

    /**
     * The highest audit id already reported (0 when no digest was ever queued).
     */
    public static function watermark(): int
    {
        return (int) DigestRun::query()->max('to_audit_id');
    }

    /**
     * The most entries one digest covers (config digest.max_entries, 2000 by default).
     */
    public static function limit(): int
    {
        return max(1, (int) config('digest.max_entries', 2000));
    }

    /**
     * @param  int  $lagSeconds  rows younger than this are left for the next digest
     * @param  int|null  $max  most entries to take; the rest waits for the next digest
     * @return self|null null when there is nothing to report yet
     */
    public static function resolve(int $lagSeconds, ?int $max = null): ?self
    {
        $max ??= self::limit();
        $lower = self::watermark();
        $eligible = fn () => self::reported()
            ->where('id', '>', $lower)
            ->where('created_at', '<=', now()->subSeconds($lagSeconds));

        // Only ids are read to find the end of the window: at most $max integers, whatever the backlog.
        $upper = $eligible()->orderBy('id')->limit($max)->pluck('id')->last();

        if ($upper === null) {
            return null;
        }

        $entries = self::reported()
            ->with('user:id,name')
            ->where('id', '>', $lower)
            ->where('id', '<=', $upper)
            ->orderBy('id')
            ->get();

        return new self($lower, (int) $entries->first()->id, (int) $upper, $entries, $eligible()->where('id', '>', $upper)->count());
    }

    /**
     * The audit rows a digest may report: those about an app or one of its comments.
     *
     * @return Builder<AuditEntry>
     */
    private static function reported(): Builder
    {
        return AuditEntry::query()->whereIn('auditable_type', [
            (new TrackedApp)->getMorphClass(),
            (new Comment)->getMorphClass(),
        ]);
    }
}
