<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Central dashboard summary API (spec 0008)
    |--------------------------------------------------------------------------
    |
    | Tokens are never stored here, only their SHA 256 hashes. With no hash
    | configured the endpoint is off (404).
    |
    */

    'deployment_key' => env('CENTRAL_DEPLOYMENT_KEY'),

    'deployment_name' => env('CENTRAL_DEPLOYMENT_NAME'),

    'token_hash_current' => env('CENTRAL_API_TOKEN_HASH_CURRENT'),

    'token_hash_next' => env('CENTRAL_API_TOKEN_HASH_NEXT'),

    'timezone' => env('CENTRAL_TIMEZONE', 'Asia/Karachi'),

    'require_https' => env('CENTRAL_API_REQUIRE_HTTPS', env('APP_ENV') === 'production'),

    'cache_seconds' => (int) env('CENTRAL_API_CACHE_SECONDS', 60),

    'currencies' => ['usd', 'gbp', 'pkr'],

    /*
    |--------------------------------------------------------------------------
    | Customer list and history (spec 0021)
    |--------------------------------------------------------------------------
    |
    | These endpoints return personal data (client names and emails). They are
    | on by default (decided after spec 0021 was written, so ten deployments need no
    | per server setting). Set CENTRAL_API_CUSTOMERS_ENABLED=false to turn them off (404).
    |
    */

    'customers' => [
        'enabled' => (bool) env('CENTRAL_API_CUSTOMERS_ENABLED', true),
        'per_page' => 25,
        'max_per_page' => 100,
        'attempts_cap' => 50,
        'payments_cap' => 100,
        'rate_limit' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Brands from PayHub Central (spec 0022)
    |--------------------------------------------------------------------------
    |
    | Central's public base URL (HTTPS) and the plain token Central holds for this
    | deployment. With either one empty, the brand sync is off. The token is read
    | only inside FetchCentralBrands and never logged.
    |
    */

    'brands' => [
        'url' => env('CENTRAL_BRANDS_URL'),
        'token' => env('CENTRAL_BRANDS_TOKEN'),
    ],

];
