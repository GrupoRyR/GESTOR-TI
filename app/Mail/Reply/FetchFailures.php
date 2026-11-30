<?php

namespace App\Mail\Reply;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Decides when the poller gives up on ONE message it cannot fetch. A message that always fails (a huge or corrupt
 * one, or one Graph chokes on, or one that kills the process while it is read) would otherwise hold the poller's
 * cursor back forever. But a Graph incident also makes fetches fail, and that says nothing about the message, so
 * giving up is slow and needs evidence:
 *
 *  - Every attempt is recorded BEFORE the fetch (begin) and forgotten only when the message is settled (clear): a
 *    run that dies in the middle of a message (memory exhaustion on a huge body) still counted that attempt.
 *  - An attempt that proves nothing about the message is undone (forgive): a 429, a database failure, or a transient
 *    error with no sign that the Graph endpoint works.
 *  - A transient error counts toward giving up only when the poller can tell it is the MESSAGE and not an outage:
 *    another fetch succeeded in the same run, or this message has been failing for over STALE_AFTER_SECONDS while the
 *    run did not meet an outage (OUTAGE_AFTER different messages failing with no success), or, whatever else is going
 *    on, for over HARD_BOUND_SECONDS (a bound so that a poison message is given up eventually). A run that ends by an
 *    exception counts the earlier failures only on a success in the same run (or the hard bound): see the command.
 *  - After THRESHOLD counted attempts the message is given up and recorded as an error (final).
 *
 * A message that failed transiently also COOLS DOWN: it is not fetched again until BACKOFF_BASE_SECONDS * 2^(n-1) have
 * passed after its n-th failure (1, 2, 4, 8, 16 and then 30 minutes at most). The run skips it without a fetch and without
 * using the fetch budget, so the messages behind it are reached in the same run, and the cursor stays at the oldest
 * message that is not settled. A run that finds STOP_AFTER different messages failing in a row with no success calls it
 * an outage and stops fetching: the work wasted on a dead endpoint is bounded.
 *
 * The state lives in the cache, keyed by the message's ledger key: the attempts that count, the moment the message first
 * failed, how many times it failed transiently and when it may be tried again. Losing it only delays the give-up and
 * makes the message eligible at once (it behaves like a fresh one). A cache that cannot be read or written never changes
 * the result of a run (it behaves as if there were no failures recorded).
 */
final class FetchFailures
{
    /** Attempts that count (failures with evidence, and attempts that never came back) after which a message is dropped. */
    public const THRESHOLD = 5;

    /** A message failing for longer than this, with no outage in sight, is counted even if no other fetch succeeded. */
    public const STALE_AFTER_SECONDS = 3600;

    /** A message failing for longer than this is counted whatever the rest of the run did: the bound that ends an endless failure. */
    public const HARD_BOUND_SECONDS = 21_600;

    /** Different messages failing transiently in one run, with no success, that make the run an outage: its failures are not counted by the 1 hour rule. */
    public const OUTAGE_AFTER = 3;

    /** Different messages failing transiently in a row that make a run stop fetching (a success in between starts the count again). */
    public const STOP_AFTER = 6;

    /** The cool-down after the first transient failure of a message; it doubles with every further one. */
    public const BACKOFF_BASE_SECONDS = 60;

    /** The longest cool-down. */
    public const BACKOFF_MAX_SECONDS = 1800;

    private const TTL_SECONDS = 86_400;

    /**
     * The cool-down after a message's n-th transient failure: 1, 2, 4, 8, 16, then 30 minutes.
     */
    public static function backoffSeconds(int $failures): int
    {
        if ($failures < 1) {
            return 0;
        }

        return min(self::BACKOFF_MAX_SECONDS, self::BACKOFF_BASE_SECONDS * (2 ** min($failures - 1, 5)));
    }

    /**
     * Records that a fetch is about to start and returns how many attempts were already outstanding for the message
     * (counted failures, and runs that began it and never finished).
     */
    public static function begin(string $key): int
    {
        $state = self::read($key);
        self::write($key, ['attempts' => $state['attempts'] + 1] + $state);

        return $state['attempts'];
    }

    /**
     * Undoes the attempt that begin() recorded: it said nothing about the message.
     */
    public static function forgive(string $key): void
    {
        $state = self::read($key);
        self::write($key, ['attempts' => max(0, $state['attempts'] - 1)] + $state);
    }

    /**
     * Notes that the fetch failed transiently (not a 429), starts the message's cool-down and returns for how many
     * seconds the message had been failing before this failure (0 for the first one).
     */
    public static function markFailed(string $key): int
    {
        $state = self::read($key);
        $now = now()->getTimestamp();
        $fails = $state['fails'] + 1;

        self::write($key, [
            'since' => $state['since'] ?? $now,
            'fails' => $fails,
            'next' => $now + self::backoffSeconds($fails),
        ] + $state);

        return $state['since'] === null ? 0 : max(0, $now - $state['since']);
    }

    /**
     * Whether the message failed transiently not long ago and must not be fetched again yet.
     */
    public static function coolingDown(string $key): bool
    {
        $next = self::read($key)['next'];
        $now = now()->getTimestamp();

        // A moment further away than the longest cool-down is not a cool-down (a corrupt record, or a clock that jumped back).
        return $next !== null && $next > $now && $next - $now <= self::BACKOFF_MAX_SECONDS;
    }

    /**
     * Outstanding attempts for the message.
     */
    public static function count(string $key): int
    {
        return self::read($key)['attempts'];
    }

    /**
     * The message is settled (or given up on): forget everything about it.
     */
    public static function clear(string $key): void
    {
        try {
            Cache::forget(self::cacheKey($key));
        } catch (Throwable) {
            // A cache that is down only delays the give-up.
        }
    }

    /**
     * @return array{attempts: int, since: int|null, fails: int, next: int|null}
     */
    private static function read(string $key): array
    {
        $none = ['attempts' => 0, 'since' => null, 'fails' => 0, 'next' => null];

        try {
            $value = Cache::get(self::cacheKey($key));
        } catch (Throwable) {
            return $none;
        }

        if (! is_array($value)) {
            return $none;
        }

        return [
            'attempts' => is_int($value['attempts'] ?? null) ? max(0, $value['attempts']) : 0,
            'since' => is_int($value['since'] ?? null) ? $value['since'] : null,
            'fails' => is_int($value['fails'] ?? null) ? max(0, $value['fails']) : 0,
            'next' => is_int($value['next'] ?? null) ? $value['next'] : null,
        ];
    }

    /**
     * @param  array{attempts: int, since: int|null, fails: int, next: int|null}  $state
     */
    private static function write(string $key, array $state): void
    {
        try {
            Cache::put(self::cacheKey($key), $state, self::TTL_SECONDS);
        } catch (Throwable) {
            // See read().
        }
    }

    private static function cacheKey(string $key): string
    {
        return 'mail:poll-replies:failures:'.hash('sha256', $key);
    }
}
