<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful' => explode(',', env('SANCTUM_STATEFUL_DOMAINS', 'console.fleetbase.io,console.fleetbase.dev,localhost,localhost:4200,127.0.0.1:4200,127.0.0.1,127.0.0.1:8000,127.0.0.1:8888,::1')),

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. If this value is null, personal access tokens do
    | not expire. This won't tweak the lifetime of first-party sessions.
    |
    */

    'expiration' => 60 * 24 * 7,

    /*
    |--------------------------------------------------------------------------
    | Token Last Used
    |--------------------------------------------------------------------------
    |
    | Sanctum writes `personal_access_tokens.last_used_at` on every request a
    | token authenticates, one UPDATE per API call. Fleetbase turns Sanctum's
    | write off and records the time itself (Fleetbase\Listeners\
    | RecordTokenLastUsed), at most once per `last_used_at_interval` seconds per
    | token. Set the interval to 0 to stop recording it altogether.
    |
    */

    'last_used_at'          => false,
    'last_used_at_interval' => (int) env('SANCTUM_LAST_USED_AT_INTERVAL', 300),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'verify_csrf_token' => App\Http\Middleware\VerifyCsrfToken::class,
        'encrypt_cookies' => App\Http\Middleware\EncryptCookies::class,
    ],
];
