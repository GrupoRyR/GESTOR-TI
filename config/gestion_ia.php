<?php

/*
 * Gestión IA (docs/gestion-ia-api.md): the deliveries API that the office coordinators call after each deployment, and
 * the verification panel that each app embeds with widget.js (contract 1.1).
 *
 * Nothing here is a secret: tokens live in the `gestion_ia_tokens` table as SHA-256 hashes only, made and revoked with
 * `php artisan gestion-ia:token`.
 */
return [
    // Refuse requests that did not arrive over HTTPS. Only a local development setup should turn this off.
    'require_https' => (bool) env('GESTION_IA_REQUIRE_HTTPS', true),

    // Requests a minute for one token, and failed token checks a minute for one client address.
    'rate_per_minute' => 60,
    'failed_auth_per_minute' => 10,

    // The audit actor of a call: «Gestión IA (<office>)», the office taken from the record (at most 40 characters).
    'actor_label' => 'Gestión IA (:office)',

    // The host pages allowed to frame the panel (/gestion-ia/panel/{app}), comma separated origins such as
    // `https://gestorcartera.example.test`. Sent as the panel's `frame-ancestors`; every other page stays DENY. Empty: the
    // panel cannot be framed anywhere (the launcher still opens it in its own window).
    'embed_origins' => env('GESTION_IA_EMBED_ORIGINS', ''),

    // Contract 1.5 (T2), `GET /api/v1/gestion-ia/bridge/changes`: calls a minute per token (its own bucket, apart from
    // `rate_per_minute`), seconds an event waits before it counts (so a transaction that commits late is not skipped) and
    // days the events are kept. Not secrets and not read from the environment; the code falls back to 10, 10 and 30.
    'bridge_changes' => [
        'per_minute' => 10,
        'settle_seconds' => 10,
        'retention_days' => 30,
    ],

    // Contract 1.5 (T2), the heartbeat of `GET /bridge/changes`: once the hub has called it, the owners get one e-mail per
    // outage when it stays silent this many minutes inside the working hours below (ISO days, 1 Monday … 7 Sunday; `from`
    // included, `until` excluded, HH:MM in `timezone`). Monday to Friday, 06:00 to 17:00 Bogotá (user decision,
    // 2026-12-11). Not read from the environment; an unusable value falls back to the defaults in
    // App\Support\GestionIa\BridgeHeartbeat.
    'bridge_heartbeat' => [
        'silent_minutes' => 15,
        'timezone' => 'America/Bogota',
        'days' => [1, 2, 3, 4, 5],
        'from' => '06:00',
        'until' => '17:00',
    ],

    // The registrable domain the Tracker shares with its host apps (for example `example.test`). widget.js opens the panel
    // in an iframe only on a host of this site, where the Tracker's SameSite=Lax session cookie is sent; on any other site
    // it opens the panel in its own window. Empty: always its own window.
    'site' => env('GESTION_IA_SITE', ''),
];
