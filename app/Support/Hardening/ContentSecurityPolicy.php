<?php

namespace App\Support\Hardening;

/**
 * The Content-Security-Policy of every page.
 *
 * The app needs no inline style and no external origin: the only inline script (the anti-flash theme
 * snippet in the layout) carries the request nonce, and `ViewsAreCspSafeTest` fails when a view adds an
 * inline `<style>`, `style=""`, `on*=""` handler or a script without the nonce. Hence no `unsafe-inline`
 * and no `unsafe-eval` anywhere, and no `style-src-attr` exception either.
 *
 * Signing in with Microsoft is a plain GET navigation to the identity provider (an `<a>`, then a redirect), which
 * `form-action`, `connect-src` and `default-src` do not govern, so no external origin is listed. The only form
 * that redirects (logout) goes back to the same origin.
 *
 * Local development is the one exception, and never in production: while Vite's dev server runs (`public/hot`), its
 * origin is added to the script, style, font, image and connect sources (see {@see developmentOrigin()}).
 */
final class ContentSecurityPolicy
{
    /**
     * @param  string|null  $developmentOrigin  an origin from {@see developmentOrigin()}: only ever given outside production,
     *                                          while Vite's hot-reload server runs. Null (always, in production) is the strict policy.
     * @param  string|null  $frameAncestors  the host origins allowed to frame this one response (only the Gestión IA panel,
     *                                       from EmbedOrigins, already reduced to plain origins); null is 'none'
     * @return array<string, string> the directives by name, in the order they are sent
     */
    public static function directives(string $nonce, ?string $developmentOrigin = null, ?string $frameAncestors = null): array
    {
        $directives = [
            'default-src' => "'self'",
            'script-src' => "'self' 'nonce-{$nonce}'",
            'style-src' => "'self'",
            'img-src' => "'self' data:",
            'font-src' => "'self'",
            'connect-src' => "'self'",
            'object-src' => "'none'",
            'base-uri' => "'self'",
            'frame-ancestors' => $frameAncestors ?? "'none'",
            'form-action' => "'self'",
        ];

        if ($developmentOrigin !== null) {
            // The dev server serves the scripts, the stylesheet, the fonts and images they reference, and the HMR
            // websocket. Nothing else is relaxed: no unsafe-inline, no unsafe-eval, no wildcard.
            $websocket = preg_replace('/^http/', 'ws', $developmentOrigin);

            foreach (['script-src', 'style-src', 'font-src', 'img-src'] as $name) {
                $directives[$name] .= ' '.$developmentOrigin;
            }
            $directives['connect-src'] .= ' '.$developmentOrigin.' '.$websocket;
        }

        return $directives;
    }

    public static function header(string $nonce, ?string $developmentOrigin = null, ?string $frameAncestors = null): string
    {
        $parts = [];
        foreach (self::directives($nonce, $developmentOrigin, $frameAncestors) as $name => $sources) {
            $parts[] = $name.' '.$sources;
        }

        return implode('; ', $parts);
    }

    /**
     * The origin (`http://[::1]:5173`) of Vite's dev server, read from the contents of the `public/hot` file, or null when
     * they are not a plain http(s) origin. Only the scheme, host and port are kept (a path, credentials or anything that
     * could inject another directive is dropped or rejects the whole value).
     */
    public static function developmentOrigin(string $hotFileContents): ?string
    {
        $url = trim($hotFileContents);
        $parts = $url === '' ? false : parse_url($url);

        if (! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)) {
            return null;
        }

        $host = (string) ($parts['host'] ?? '');

        if (preg_match('/^(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?)$/D', $host) !== 1) {
            return null;
        }

        return $parts['scheme'].'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** Powerful browser features the app never uses, denied for the page and any frame. */
    public static function permissionsPolicy(): string
    {
        $features = [
            'accelerometer', 'bluetooth', 'camera', 'display-capture', 'geolocation', 'gyroscope',
            'hid', 'magnetometer', 'microphone', 'midi', 'payment', 'serial', 'usb', 'xr-spatial-tracking',
        ];

        return implode(', ', array_map(fn (string $feature) => $feature.'=()', $features));
    }
}
