<?php

namespace App\Support\GestionIa;

/**
 * The host pages that may frame the verification panel (`config('gestion_ia.embed_origins')`, from
 * GESTION_IA_EMBED_ORIGINS, comma separated).
 *
 * Only plain origins are kept: `https://host[:port]` (and `http://` for localhost only, outside production). A value
 * with a path, a wildcard, a quote, a semicolon or a space is dropped whole, so nothing from the setting can add another
 * directive to the Content-Security-Policy it goes into.
 */
final class EmbedOrigins
{
    private const ORIGIN = '/^(?:https:\/\/[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+|http:\/\/(?:localhost|127\.0\.0\.1))(?::[0-9]{1,5})?$/D';

    /** @return list<string> */
    public static function all(): array
    {
        $configured = config('gestion_ia.embed_origins');
        $values = is_array($configured) ? $configured : explode(',', (string) $configured);
        $origins = [];

        foreach ($values as $value) {
            $origin = strtolower(trim((string) $value));

            // Plain http (localhost only) is for local development; production never lets a local page frame the panel.
            $local = str_starts_with($origin, 'http://');

            if ($origin !== '' && preg_match(self::ORIGIN, $origin) === 1 && ! ($local && config('app.env') === 'production')) {
                $origins[] = $origin;
            }
        }

        return array_values(array_unique($origins));
    }

    public static function allows(string $origin): bool
    {
        return in_array($origin, self::all(), true);
    }

    /** The `frame-ancestors` sources of the panel, or `'none'` when no host is configured. */
    public static function frameAncestors(): string
    {
        $origins = self::all();

        return $origins === [] ? "'none'" : implode(' ', $origins);
    }
}
