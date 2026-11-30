<?php

namespace App\Mail\Reply;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * The poller's forward position in the mailbox: everything received BEFORE it is either in the ledger or was
 * processed. It only ever moves forward, and only as far as the oldest message that is not processed yet,
 * so it can never skip a message; the ledger stays the authority on what was handled.
 *
 * It lives in the cache. Losing it costs nothing: the poller then starts at the newest ledger row and still looks
 * back `overlap_minutes` before it.
 */
final class InboxCursor
{
    public const KEY = 'mail:poll-replies:cursor';

    private const FORMAT = 'Y-m-d\TH:i:s\Z';

    public static function get(): ?CarbonImmutable
    {
        $value = Cache::get(self::KEY);

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value) !== 1) {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC');
    }

    public static function put(CarbonInterface $at): void
    {
        Cache::forever(self::KEY, CarbonImmutable::instance($at)->utc()->format(self::FORMAT));
    }
}
