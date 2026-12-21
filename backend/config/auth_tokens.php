<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Access Token Lifetime
    |--------------------------------------------------------------------------
    |
    | Short-lived bearer access tokens are issued as Sanctum personal access
    | tokens with an explicit expires_at timestamp. The browser keeps them in
    | memory only and refreshes them before/after expiry using the rotating
    | refresh token.
    |
    */

    'access_ttl_minutes' => (int) env('AUTH_ACCESS_TOKEN_TTL_MINUTES', 10),

    /*
    |--------------------------------------------------------------------------
    | Refresh Token / Session Idle Lifetime
    |--------------------------------------------------------------------------
    |
    | A session expires if it has not been refreshed within this window.
    | Every successful refresh rolls the idle window forward, capped by the
    | absolute session lifetime below.
    |
    */

    'refresh_idle_minutes' => (int) env('AUTH_REFRESH_TOKEN_IDLE_MINUTES', 10080),

    /*
    |--------------------------------------------------------------------------
    | Absolute Session Lifetime
    |--------------------------------------------------------------------------
    |
    | Hard upper bound on a session regardless of activity. Once reached the
    | session can no longer be refreshed and re-authentication is required.
    |
    */

    'session_absolute_minutes' => (int) env('AUTH_SESSION_ABSOLUTE_MINUTES', 43200),

    /*
    |--------------------------------------------------------------------------
    | Legacy Sanctum Token Grace Window
    |--------------------------------------------------------------------------
    |
    | Tokens issued before this release have no expires_at and no linked auth
    | session. The migration sets their expires_at to now + this grace window
    | so already-signed-in users are not silently logged out, while legacy
    | tokens still age out instead of living forever.
    |
    */

    'legacy_token_grace_minutes' => (int) env('AUTH_LEGACY_TOKEN_GRACE_MINUTES', 1440),

    /*
    |--------------------------------------------------------------------------
    | Refresh Token Entropy
    |--------------------------------------------------------------------------
    |
    | Number of random bytes per refresh token (hex encoded). 32 bytes = 256
    | bits of entropy and a 64 character token.
    |
    */

    'refresh_token_bytes' => 32,

];
