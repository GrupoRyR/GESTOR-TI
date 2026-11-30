<?php

namespace App\Mail\Reply;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * When the reply poller last ran, how it ended and how many messages it listed: one small record in the cache.
 *
 * It holds the time, `ok` or the NAME of the error class (never a message: that can carry an address or a subject) and a
 * count. It lives in the cache, so a cache wipe resets it (the admin screen says so), and it can never become the reason a poll or a page
 * fails: reading and writing swallow every error.
 */
final class PollHeartbeat
{
    public const KEY = 'mail:poll-replies:heartbeat';

    /** A run older than this, while the inbox is enabled, means the cron or the poller is not running. */
    public const STALE_AFTER_MINUTES = 10;

    private const FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * @param  string|null  $errorClass  the exception class on a failed run; reduced to a plain class name, `Error` if it is not one
     */
    public static function record(bool $ok, ?string $errorClass, int $seen): void
    {
        try {
            Cache::forever(self::KEY, [
                'at' => CarbonImmutable::now('UTC')->format(self::FORMAT),
                'ok' => $ok,
                'error' => $ok ? null : self::className($errorClass),
                'seen' => max(0, $seen),
            ]);
        } catch (Throwable) {
            // The heartbeat is information, never a dependency.
        }
    }

    /**
     * @return array{at: CarbonImmutable, ok: bool, error: string|null, seen: int}|null null when nothing was recorded, the record cannot be read or the cache is down
     */
    public static function read(): ?array
    {
        try {
            $stored = Cache::get(self::KEY);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($stored) || ! is_string($stored['at'] ?? null) || ! is_bool($stored['ok'] ?? null) || ! is_int($stored['seen'] ?? null) || $stored['seen'] < 0) {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $stored['at']) !== 1) {
            return null;
        }

        $error = $stored['error'] ?? null;
        if ($stored['ok'] ? $error !== null : ($error === null || preg_match('/^[A-Za-z0-9_]{1,64}$/D', (string) $error) !== 1)) {
            return null;
        }

        try {
            $at = CarbonImmutable::createFromFormat(self::FORMAT, $stored['at'], 'UTC');
        } catch (Throwable) {
            return null;
        }

        return $at === false ? null : ['at' => $at, 'ok' => $stored['ok'], 'error' => $error, 'seen' => $stored['seen']];
    }

    /**
     * Whether the last run is too old: no record at all counts as old. A clock a little ahead is not.
     *
     * @param  array{at: CarbonImmutable, ok: bool, error: string|null, seen: int}|null  $beat
     */
    public static function isStale(?array $beat, ?CarbonImmutable $now = null): bool
    {
        if ($beat === null) {
            return true;
        }

        return $beat['at']->lt(($now ?? CarbonImmutable::now('UTC'))->subMinutes(self::STALE_AFTER_MINUTES));
    }

    private static function className(?string $class): string
    {
        $name = $class === null ? '' : class_basename($class);

        return preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name) === 1 ? $name : 'Error';
    }
}
