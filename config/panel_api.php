<?php

/*
 * The Panel API (docs/panel-api.md): one machine caller, one app.
 *
 * Nothing here is a secret by itself: the token is never stored, only its SHA-256 hash, and the hash lives in the
 * environment of the server (variable name below). An empty hash turns the API off.
 */
return [
    // Code of the app the token may touch. Never read from a request.
    'app_code' => env('PANEL_API_APP_CODE'),

    // SHA-256 (64 hex characters) of the token. Made by `php artisan panel-api:token`.
    'token_hash' => env('PANEL_API_TOKEN_HASH'),

    // Shown as the actor in the audit log and the history of the app.
    'actor_label' => 'Panel (coordinador)',

    // Refuse requests that did not arrive over HTTPS. Only a local development setup should turn this off.
    'require_https' => (bool) env('PANEL_API_REQUIRE_HTTPS', true),

    // Requests a minute for the token, and failed token checks a minute for one client address.
    'rate_per_minute' => 60,
    'failed_auth_per_minute' => 10,
];
