<?php

use App\Services\PaymentAttempts\Extractors\CloverAttemptExtractor;
use App\Services\PaymentAttempts\Extractors\DodoAttemptExtractor;
use App\Services\PaymentAttempts\Extractors\PaddleAttemptExtractor;
use App\Services\PaymentAttempts\Extractors\RevolutAttemptExtractor;
use App\Services\PaymentAttempts\Extractors\SquareAttemptExtractor;
use App\Services\PaymentAttempts\Extractors\StripeAttemptExtractor;
use App\Services\PaymentAttempts\Extractors\VivaAttemptExtractor;
use App\Services\PaymentAttempts\Extractors\WhopAttemptExtractor;
use App\Services\PaymentAttempts\Extractors\ZiinaAttemptExtractor;

return [

    /*
    | Provider value => extractor class (spec 0016). Adding a provider to the shared attempt log
    | is one class implementing AttemptExtractor plus one line here.
    */
    'extractors' => [
        'stripe' => StripeAttemptExtractor::class,
        'revolut' => RevolutAttemptExtractor::class,
        'square' => SquareAttemptExtractor::class,
        'viva' => VivaAttemptExtractor::class,
        'whop' => WhopAttemptExtractor::class,
        'clover' => CloverAttemptExtractor::class,
        'dodo' => DodoAttemptExtractor::class,
        'paddle' => PaddleAttemptExtractor::class,
        'ziina' => ZiinaAttemptExtractor::class,
    ],

    'limits' => [
        'string_length' => 500,
        'max_depth' => 4,
        'max_body_bytes' => 8192,
        'page_rows' => 100,
    ],

];
