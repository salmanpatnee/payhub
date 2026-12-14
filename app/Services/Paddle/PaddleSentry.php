<?php

namespace App\Services\Paddle;

use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\Scope;
use Throwable;

/**
 * One Paddle finding to Sentry (spec 0019, AC-13): tag `payment.provider=paddle`, grouped by reason and never by
 * the unique payment reference. Resolved from the container so tests can swap it. It never throws.
 * Callers pass no secrets, checkout URLs or email addresses.
 */
class PaddleSentry
{
    /** @param  array<string, mixed>  $context */
    public function capture(string $reason, array $context = [], string $level = 'error'): void
    {
        if (! class_exists(SentrySdk::class)) {
            return;
        }

        try {
            \Sentry\withScope(function (Scope $scope) use ($reason, $context, $level): void {
                $scope->setTag('payment.provider', 'paddle');
                $scope->setTag('paddle.reason', $reason);
                $scope->setContext('paddle', $context);
                $scope->setFingerprint(['paddle', $reason]);
                $scope->setLevel(new Severity($level));

                \Sentry\captureMessage('Paddle: '.str_replace('_', ' ', $reason));
            });
        } catch (Throwable) {
            // Sentry must never break the webhook.
        }
    }
}
