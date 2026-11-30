<?php

namespace App\Support\Hardening;

/**
 * Reads the TRUSTED_PROXIES setting: which proxies may tell the app the client IP and the scheme (X-Forwarded-*).
 *
 * Empty (the default) trusts nobody, which is right for a plain cPanel/Apache host. `*` trusts whichever address is
 * calling, for a host that is only reachable through its proxy. Otherwise a comma-separated list of IP addresses or
 * CIDR ranges. An entry that is neither is dropped and can never widen the trust; `app:preflight` warns about it.
 */
final class TrustedProxies
{
    /** Shorter prefixes are reported as "trusts whichever address calls" by the preflight. */
    private const MIN_IPV4_PREFIX = 8;

    private const MIN_IPV6_PREFIX = 16;

    /**
     * @return array<int, string>|string `'*'`, or the valid entries (empty = trust nobody)
     */
    public static function parse(?string $setting): array|string
    {
        $entries = self::entries($setting);

        if (in_array('*', $entries, true)) {
            return '*';
        }

        return array_values(array_filter($entries, self::valid(...)));
    }

    /**
     * The entries that are not an IP address, a CIDR range or `*`.
     *
     * @return list<string>
     */
    public static function invalid(?string $setting): array
    {
        return array_values(array_filter(self::entries($setting), fn (string $entry) => $entry !== '*' && ! self::valid($entry)));
    }

    /**
     * The valid CIDR entries so short a prefix that they trust a large part of the internet (an IPv4 prefix shorter than
     * /8, an IPv6 prefix shorter than /16: `0.0.0.0/0` and `::/0` are the extreme cases). The middleware still honours them
     * (that is the documented behaviour); this only feeds the preflight report.
     *
     * @return list<string>
     */
    public static function broad(?string $setting): array
    {
        return array_values(array_filter(self::entries($setting), function (string $entry) {
            if (! self::valid($entry) || ! str_contains($entry, '/')) {
                return false;
            }

            [$address, $prefix] = explode('/', $entry);

            return (int) $prefix < (str_contains($address, ':') ? self::MIN_IPV6_PREFIX : self::MIN_IPV4_PREFIX);
        }));
    }

    /** @return list<string> */
    private static function entries(?string $setting): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', (string) $setting)),
            fn (string $entry) => $entry !== '',
        ));
    }

    private static function valid(string $entry): bool
    {
        $parts = explode('/', $entry);

        if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (count($parts) === 1) {
            return true;
        }

        $max = str_contains($parts[0], ':') ? 128 : 32;

        return preg_match('/^\d{1,3}$/D', $parts[1]) === 1 && (int) $parts[1] <= $max;
    }
}
