<?php

use App\Support\Hardening\HstsSettings;

/*
|--------------------------------------------------------------------------
| Hardening
|--------------------------------------------------------------------------
|
| Settings read by the security headers middleware (App\Http\Middleware\SecurityHeaders) and by the
| proxy and cookie hardening. The values that differ per server come from the environment; the
| defaults are the safe ones for a plain cPanel host that serves the app on its own domain.
|
*/

return [

    /*
    | TRUSTED_PROXIES: which proxies may tell the app the client IP and scheme (X-Forwarded-*). Empty (the default) trusts
    | nobody; `*` trusts whichever address is calling (only when the app is reachable through its proxy alone); otherwise a
    | comma-separated list of IP addresses or CIDR ranges. It matters because the sign-in throttle counts per client IP.
    | See App\Support\Hardening\TrustedProxies. Kept as the raw string; parsed per request.
    */
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    /*
    | Strict-Transport-Security. Sent only on a secure request while APP_ENV is production (a
    | local http server must never pin https). "include_subdomains" is off because the host may
    | share the domain with other sites. The header never carries `preload`: submitting a domain
    | to the browsers' preload list is a one-way decision for the whole domain.
    | A max_age of 0 (or enabled=false) sends no header at all. A value that cannot be read (a typo like `flase` or
    | `abc`) falls back to the secure default (enabled, one year) instead of turning HSTS off; see HstsSettings.
    */
    'hsts' => [
        'enabled' => HstsSettings::enabled(env('SECURITY_HSTS_ENABLED')),
        'max_age' => HstsSettings::maxAge(env('SECURITY_HSTS_MAX_AGE')),
        'include_subdomains' => HstsSettings::includeSubdomains(env('SECURITY_HSTS_INCLUDE_SUBDOMAINS')),
    ],

];
