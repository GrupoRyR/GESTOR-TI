<?php

namespace App\Mail\Digest;

use App\Models\DigestRun;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The time of day (HH:MM, America/Bogota) at which digest:send is due, and the rules that decide when the scheduler runs it.
 *
 * Where the time comes from: the value an admin stored on screen (settings table, key `digest.time`), else DIGEST_TIME
 * from the environment (config digest.time), else 06:00. effectiveTime() is for display and never throws.
 *
 * How the scheduler uses it (routes/console.php): digest:send is scheduled EVERY MINUTE with a `when()` filter and a
 * `before()` callback. Neither runs at boot (so `artisan migrate` and a database outage cannot break booting).
 *
 * - dueNow() is the filter and is READ ONLY. Laravel evaluates `when()` filters before the overlap rejection of
 *   withoutOverlapping, so a filter that consumed anything would burn the day when the event is then skipped. It answers
 *   true only when ALL of these hold: the Bogota clock is inside the catch-up window that starts at the effective time
 *   (CATCH_UP_MINUTES long, cut at midnight); today has no attempt marker in the cache; and no digest_runs row was
 *   created today (Bogota date), which keeps the once-a-day rule after a cache wipe. The cache check is first and cheap,
 *   so most minutes cost no digest_runs query, and outside the window nothing but the settings read happens.
 * - markAttempt() is the `before()` callback: it runs only when the event really starts and writes the marker.
 *
 * A stored time that cannot be READ (database error) makes the digest not due; it is never replaced by the configured
 * time, which could send at the wrong hour. "No row" and a missing settings table are different: they use the
 * configured time. A digest_runs read that fails is also "not due". Not due means the next minute asks again.
 *
 * Consequences:
 *
 * - a missed minute or a cron hiccup is caught up the same day, once, for up to CATCH_UP_MINUTES after the time; after
 *   that the day is given up and the next day's window applies, so a deploy or a cron that comes back at 22:40 does not
 *   send at an arbitrary hour (run `php artisan digest:send` by hand if one is wanted);
 * - changing the time to an earlier hour after today's attempt never sends a second digest the same day, and changing it
 *   to a later hour before the old one delays today's run;
 * - an attempt is made once a day even if it fails (same as before the time was editable);
 * - a day without changes still sends nothing (digest:send skips an empty window); that attempt leaves no digest_runs row,
 *   so only the cache marker stops the minutes that follow. If the cache is wiped inside the window, digest:send is tried
 *   again each minute until the window ends, which is cheap and sends nothing;
 * - two runs in the same minute cannot both send: withoutOverlapping holds a mutex, and the unique keys of digest_runs and
 *   of the outbox are the last guard;
 * - if the cache itself is down the marker cannot be kept, so the filter falls back to the exact minute (due only when
 *   the clock reads HH:MM) rather than running every minute inside the window.
 */
final class DigestSchedule
{
    public const DEFAULT_TIME = '06:00';

    public const TIMEZONE = 'America/Bogota';

    /** The effective time comes from the settings table (adjusted on screen). */
    public const SOURCE_STORED = 'stored';

    /** The effective time comes from DIGEST_TIME or the built-in default. */
    public const SOURCE_DEFAULT = 'default';

    /** Minutes after the effective time during which a missed digest is still caught up; then the day is given up. */
    public const CATCH_UP_MINUTES = 120;

    /** How long the once-a-day attempt marker is kept: longer than a day, so it never expires inside its own day. */
    private const ATTEMPT_TTL_SECONDS = 172800;

    /**
     * The time in force: the one stored on screen, else the configured one. Never throws.
     */
    public static function effectiveTime(): string
    {
        return Settings::get(Settings::DIGEST_TIME) ?? self::time();
    }

    /**
     * Where effectiveTime() comes from: SOURCE_STORED or SOURCE_DEFAULT.
     */
    public static function timeSource(): string
    {
        return Settings::get(Settings::DIGEST_TIME) !== null ? self::SOURCE_STORED : self::SOURCE_DEFAULT;
    }

    /**
     * Is digest:send due right now? The scheduler's `when()` filter: READ ONLY, see the class comment.
     */
    public static function dueNow(): bool
    {
        $lookup = Settings::lookup(Settings::DIGEST_TIME);

        // Could not read the stored time: do not guess a default, ask again next minute.
        if ($lookup->failed) {
            return false;
        }

        $now = now(self::TIMEZONE)->toImmutable();
        $start = self::minuteOfDay($lookup->value ?? self::time());
        $current = self::minuteOfDay($now->format('H:i'));

        if ($current < $start || $current >= $start + self::CATCH_UP_MINUTES) {
            return false;
        }

        try {
            if (Cache::has(self::attemptKey($now))) {
                return false;
            }
        } catch (Throwable) {
            // No marker can be kept: the exact minute only, never every minute of the window.
            if ($current !== $start) {
                return false;
            }
        }

        return ! self::queuedToday($now);
    }

    /**
     * The `before()` callback of the event: records that today's attempt started. Runs only when the event runs, never
     * when it was skipped (an overlapping run), so a skipped minute does not burn the day.
     */
    public static function markAttempt(): void
    {
        try {
            Cache::put(self::attemptKey(now(self::TIMEZONE)), 1, self::ATTEMPT_TTL_SECONDS);
        } catch (Throwable) {
            // The exact-minute fallback of dueNow() covers a cache that is down.
        }
    }

    /**
     * The next moment the scheduler will run the digest, in Bogota time: later today before the time, the next minute
     * inside the window when today was not attempted, otherwise tomorrow. A display approximation (it reads the cache
     * marker, not digest_runs).
     */
    public static function nextRun(): CarbonImmutable
    {
        $now = now(self::TIMEZONE)->toImmutable();
        $time = self::effectiveTime();
        $start = self::minuteOfDay($time);
        $current = self::minuteOfDay($now->format('H:i'));
        $todayAt = $now->setTime(intdiv($start, 60), $start % 60, 0);

        try {
            $attempted = Cache::has(self::attemptKey($now));
        } catch (Throwable) {
            $attempted = false;
        }

        return match (true) {
            $attempted => $todayAt->addDay(),
            $current < $start => $todayAt,
            $current < $start + self::CATCH_UP_MINUTES => $now->addMinute()->startOfMinute(),
            default => $todayAt->addDay(),
        };
    }

    /**
     * Was a digest queued today (Bogota date)? A read that fails answers "yes": not due is the safe side.
     */
    private static function queuedToday(CarbonInterface $now): bool
    {
        try {
            $zone = (string) config('app.timezone');

            return DigestRun::query()
                ->whereBetween('created_at', [$now->startOfDay()->setTimezone($zone), $now->endOfDay()->setTimezone($zone)])
                ->exists();
        } catch (Throwable) {
            return true;
        }
    }

    private static function minuteOfDay(string $clock): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $clock));

        return $hour * 60 + $minute;
    }

    private static function attemptKey(CarbonInterface $now): string
    {
        return 'digest:attempt:'.$now->format('Y-m-d');
    }

    public static function time(): string
    {
        $configured = config('digest.time');

        if (is_string($configured)) {
            // Only spaces are trimmed: a trailing line break makes the value invalid.
            $time = trim($configured, ' ');

            if (preg_match('/\A([01][0-9]|2[0-3]):[0-5][0-9]\z/', $time) === 1) {
                return $time;
            }
        }

        if (self::shouldWarnToday()) {
            Log::warning('DIGEST_TIME is not a valid HH:MM (24 hours) time; the digest is scheduled at '.self::DEFAULT_TIME.'.');
        }

        return self::DEFAULT_TIME;
    }

    /**
     * This runs on every artisan boot (the scheduler starts every minute), so the warning is written
     * at most once a day. A cache that is down must never stop the application from booting: then
     * the warning is simply written.
     */
    private static function shouldWarnToday(): bool
    {
        try {
            return Cache::add('digest:time-warning:'.now()->format('Y-m-d'), 1, 86400);
        } catch (Throwable) {
            return true;
        }
    }
}
