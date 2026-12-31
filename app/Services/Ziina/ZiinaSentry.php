<?php

namespace App\Services\Ziina;

use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\Scope;
use Throwable;

/**
 * One Ziina finding to Sentry (spec 0024): tag `payment.provider=ziina`, grouped by reason, never by the payment.
 * Callers pass no secrets, checkout URLs or email addresses. It never throws.
 */
class ZiinaSentry
{
    /** @param  array<string, mixed>  $context */
    public function capture(string $reason, array $context = [], string $level = 'error'): void
    {
        if (! class_exists(SentrySdk::class)) {
            return;
        }

        try {
            \Sentry\withScope(function (Scope $scope) use ($reason, $context, $level): void {
                $scope->setTag('payment.provider', 'ziina');
                $scope->setTag('ziina.reason', $reason);
                $scope->setContext('ziina', $context);
                $scope->setFingerprint(['ziina', $reason]);
                $scope->setLevel(new Severity($level));

                \Sentry\captureMessage('Ziina: '.str_replace('_', ' ', $reason));
            });
        } catch (Throwable) {
            // Sentry must never break a payment.
        }
    }
}
