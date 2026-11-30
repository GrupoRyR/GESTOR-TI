<?php

namespace App\Mail\Reply;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * How long a message whose sender could not be verified yet (`dmarc=temperror`) has been waiting. It is looked at ONE more
 * time and not for ever: on its MAX_RUNS-th run (the first one defers, the second settles), or once it has been waiting
 * MAX_SECONDS, the poller settles it as `ignored` / `auth_temperror`. Every look is a full fetch of the message and the
 * headers of a stored message do not change, so the deferral is capped at one extra fetch. The count lives in the cache,
 * keyed by the ledger key; losing it only gives the message another run, and a cache that cannot be used (it raises, or
 * refuses the write without saying so) makes it settle at once (fail closed).
 */
final class AuthDeferrals
{
    public const MAX_RUNS = 2;

    public const MAX_SECONDS = 1800;

    private const TTL_SECONDS = 7200;

    /**
     * Counts one more run for the message.
     *
     * @return array{0: int, 1: int} the number of runs including this one, and the seconds since the first
     */
    public static function record(string $key): array
    {
        $now = now()->getTimestamp();

        try {
            $value = Cache::get(self::cacheKey($key));
            $runs = is_array($value) && is_int($value['runs'] ?? null) ? $value['runs'] : 0;
            $since = is_array($value) && is_int($value['since'] ?? null) ? $value['since'] : $now;

            // A store can refuse the write WITHOUT raising (put() returns false): the count would never grow and the message
            // would be postponed for ever. What cannot be remembered cannot be postponed.
            if (Cache::put(self::cacheKey($key), ['runs' => $runs + 1, 'since' => $since], self::TTL_SECONDS) !== true) {
                return [self::MAX_RUNS, self::MAX_SECONDS];
            }
        } catch (Throwable) {
            return [self::MAX_RUNS, self::MAX_SECONDS];
        }

        return [$runs + 1, max(0, $now - $since)];
    }

    /**
     * Whether the message has waited long enough.
     *
     * @param  array{0: int, 1: int}  $state  what record() returned
     */
    public static function exhausted(array $state): bool
    {
        return $state[0] >= self::MAX_RUNS || $state[1] >= self::MAX_SECONDS;
    }

    public static function clear(string $key): void
    {
        try {
            Cache::forget(self::cacheKey($key));
        } catch (Throwable) {
            // Expires on its own.
        }
    }

    private static function cacheKey(string $key): string
    {
        return 'mail:poll-replies:auth-deferrals:'.hash('sha256', $key);
    }
}
