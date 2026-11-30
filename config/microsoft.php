<?php

/*
|--------------------------------------------------------------------------
| Microsoft Entra ID (OpenID Connect) sign-in
|--------------------------------------------------------------------------
|
| Multi-tenant app registration: the authority is "organizations" (work or
| school accounts only) and every id_token is validated against its own
| tenant id. Secrets come only from the environment; nothing is hard-coded.
|
*/

return [

    'client_id' => env('MICROSOFT_CLIENT_ID'),

    'client_secret' => env('MICROSOFT_CLIENT_SECRET'),

    // Defaults to /auth/microsoft/callback on the current app URL.
    'redirect_uri' => env('MICROSOFT_REDIRECT_URI'),

    'authority' => 'https://login.microsoftonline.com/organizations',

    'jwks_uri' => 'https://login.microsoftonline.com/organizations/discovery/v2.0/keys',

    // %s is the token's own "tid" claim.
    'issuer_template' => 'https://login.microsoftonline.com/%s/v2.0',

    'scopes' => ['openid', 'profile', 'email'],

    // Clock skew tolerated on exp/nbf, in seconds.
    'leeway' => 60,

    // How long the signing keys stay cached, in seconds (24 h).
    'jwks_ttl' => 86400,

    // Minimum seconds between forced key refetches caused by an unknown kid.
    'jwks_refetch_cooldown' => 60,

    // Seconds the authorization request (state, nonce, PKCE) stays valid.
    'authorization_ttl' => 600,

    'http_timeout' => 10,

];
