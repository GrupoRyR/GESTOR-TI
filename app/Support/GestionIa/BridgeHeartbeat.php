<?php

namespace App\Support\GestionIa;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Throwable;

/**
 * The settings of the hub's heartbeat (contract 1.5): how many silent minutes make an outage and the working hours in
 * which silence counts. Read from `config/gestion_ia.php` (`bridge_heartbeat`); every value that is missing or unusable
 * falls back to the default here, so the server never needs an environment value for it.
 *
 * Defaults: 15 minutes, America/Bogota, Monday to Friday, 06:00 to 17:00 (the end excluded).
 */
final class BridgeHeartbeat
{
    public const SILENT_MINUTES = 15;

    public const TIMEZONE = 'America/Bogota';

    /** @var list<int> ISO days: 1 Monday … 7 Sunday */
    public const DAYS = [1, 2, 3, 4, 5];

    public const FROM = '06:00';

    public const UNTIL = '17:00';

    private const TIME_PATTERN = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    public static function silentMinutes(): int
    {
        $minutes = self::setting('silent_minutes');

        return is_int($minutes) && $minutes >= 1 && $minutes <= 24 * 60 ? $minutes : self::SILENT_MINUTES;
    }

    /**
     * The start of today's working window when $now is inside it (start included, end excluded), or null when $now is
     * out of hours.
     */
    public static function windowStart(CarbonInterface $now): ?CarbonImmutable
    {
        $local = CarbonImmutable::instance($now)->setTimezone(self::timezone());
        [$from, $until] = self::hours();

        if (! in_array($local->dayOfWeekIso, self::days(), true)) {
            return null;
        }

        $start = $local->setTimeFromTimeString($from);
        $end = $local->setTimeFromTimeString($until);

        return $local->gte($start) && $local->lt($end) ? $start : null;
    }

    private static function timezone(): string
    {
        $zone = self::setting('timezone');

        if (is_string($zone) && $zone !== '') {
            try {
                new DateTimeZone($zone);

                return $zone;
            } catch (Throwable) {
                // An unknown zone falls back to the default below.
            }
        }

        return self::TIMEZONE;
    }

    /** @return list<int> */
    private static function days(): array
    {
        $days = self::setting('days');

        if (! is_array($days) || $days === []) {
            return self::DAYS;
        }

        foreach ($days as $day) {
            if (! is_int($day) || $day < 1 || $day > 7) {
                return self::DAYS;
            }
        }

        return array_values(array_unique($days));
    }

    /** @return array{0: string, 1: string} */
    private static function hours(): array
    {
        $from = self::setting('from');
        $until = self::setting('until');

        if (is_string($from) && is_string($until)
            && preg_match(self::TIME_PATTERN, $from) === 1 && preg_match(self::TIME_PATTERN, $until) === 1
            && $from < $until) {
            return [$from, $until];
        }

        return [self::FROM, self::UNTIL];
    }

    private static function setting(string $key): mixed
    {
        $settings = config('gestion_ia.bridge_heartbeat');

        return is_array($settings) ? ($settings[$key] ?? null) : null;
    }
}
