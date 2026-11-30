<?php

namespace App\Support\Hardening;

/**
 * Reads the SECURITY_HSTS_* environment values for config/security.php.
 *
 * A value that is not recognisable (a typo such as `flase`, `max-age=abc`, a negative number) falls back to the secure
 * default instead of silently switching HSTS off, the same rule {@see SessionCookie} follows for the cookie flag. To turn
 * HSTS off on purpose write `false` (or `0` for the age); an empty value counts as unset.
 */
final class HstsSettings
{
    /** One year, the value browsers expect before they will honour a preload submission (which this app never sends). */
    public const DEFAULT_MAX_AGE = 31536000;

    public static function enabled(mixed $value): bool
    {
        return self::boolean($value) ?? true;
    }

    public static function includeSubdomains(mixed $value): bool
    {
        return self::boolean($value) ?? false;
    }

    public static function maxAge(mixed $value): int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : self::DEFAULT_MAX_AGE;
        }

        if (is_string($value) && preg_match('/^\s*\d{1,10}\s*$/D', $value) === 1) {
            return (int) trim($value);
        }

        return self::DEFAULT_MAX_AGE;
    }

    private static function boolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }
}
