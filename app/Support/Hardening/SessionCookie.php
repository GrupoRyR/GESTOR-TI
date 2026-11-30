<?php

namespace App\Support\Hardening;

/**
 * Default of the session cookie `Secure` flag (config/session.php).
 *
 * An https APP_URL means the app is served over https, so the cookie is marked Secure without anyone having to
 * remember SESSION_SECURE_COOKIE. An explicit SESSION_SECURE_COOKIE (true or false) still wins; a value that is not a
 * recognisable boolean (empty, a typo) is ignored rather than switching the protection off.
 */
final class SessionCookie
{
    public static function secure(mixed $explicit, mixed $appUrl): bool
    {
        $blank = $explicit === null || (is_string($explicit) && trim($explicit) === '');
        $setting = is_bool($explicit) ? $explicit : ($blank ? null : filter_var($explicit, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE));

        if (is_bool($setting)) {
            return $setting;
        }

        return str_starts_with(strtolower(trim((string) $appUrl)), 'https://');
    }
}
