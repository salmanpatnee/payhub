<?php

namespace App\Services\Dodo;

use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\Scope;
use Throwable;

/**
 * One Dodo finding to Sentry (spec 0017, AC-12): tag `payment.provider=dodo`, grouped by reason and never by
 * the unique payment reference. Resolved from the container so tests can swap it. It never throws.
 * Callers pass no secrets, checkout URLs or email addresses.
 */
class DodoSentry
{
    /** @param  array<string, mixed>  $context */
    public function capture(string $reason, array $context = [], string $level = 'error'): void
    {
        if (! class_exists(SentrySdk::class)) {
            return;
        }

        try {
            \Sentry\withScope(function (Scope $scope) use ($reason, $context, $level): void {
                $scope->setTag('payment.provider', 'dodo');
                $scope->setTag('dodo.reason', $reason);
                $scope->setContext('dodo', $context);
                $scope->setFingerprint(['dodo', $reason]);
                $scope->setLevel(new Severity($level));

                \Sentry\captureMessage('Dodo: '.str_replace('_', ' ', $reason));
            });
        } catch (Throwable) {
            // Sentry must never break the webhook.
        }
    }
}
