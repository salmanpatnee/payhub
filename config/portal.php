<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sales portal "payment completed" message (spec 0020)
    |--------------------------------------------------------------------------
    |
    | A deployment sends nothing unless url, secret, source and start are all set.
    | The url must be https. The secret is this deployment's own signing secret.
    | start is a Y-m-d date (app timezone): only payments completed on or after it are sent.
    |
    */

    'url' => env('PORTAL_WEBHOOK_URL'),

    'secret' => env('PORTAL_WEBHOOK_SECRET'),

    'source' => env('PORTAL_WEBHOOK_SOURCE'),

    'start' => env('PORTAL_WEBHOOK_START'),

    'timeout_seconds' => 10,

    'give_up_hours' => 48,

    'max_backoff_minutes' => 60,

    'batch' => 50,

];
