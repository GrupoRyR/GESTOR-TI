<?php

namespace App\Mail\Support;

use RuntimeException;

/**
 * The base URL that the links of an e-mail are built from (APP_URL, never the request's Host header).
 *
 * The body of an e-mail is frozen in the outbox row, so in production a base that cannot work for
 * the readers (empty, not https, or this machine) must stop the e-mail instead of queuing dead
 * links. Outside production any value is accepted (local development uses http://localhost).
 */
final class DeliverableBaseUrl
{
    /**
     * @return string the base URL without a trailing slash
     *
     * @throws RuntimeException in production when the base is unusable
     */
    public static function assert(): string
    {
        $url = trim((string) config('app.url'));

        if (app()->isProduction()) {
            $parts = parse_url($url);
            $host = strtolower((string) (is_array($parts) ? ($parts['host'] ?? '') : ''));
            $loopback = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1', '0.0.0.0'], true)
                || str_starts_with($host, '127.')
                || str_ends_with($host, '.localhost')
                || str_ends_with($host, '.test');

            if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || $host === '' || $loopback) {
                throw new RuntimeException('APP_URL must be the public https address of the app in production (it is empty, not https, or points to this machine); the links of the e-mail would be dead.');
            }
        }

        return rtrim($url, '/');
    }
}
