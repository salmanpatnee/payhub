<?php

namespace App\Services\PaymentAttempts\Extractors;

use App\Models\Payment;
use App\Models\ZiinaIntent;
use App\Services\PaymentAttempts\AttemptData;
use App\Services\PaymentAttempts\AttemptExtractor;

/**
 * Payload: ZiinaIntentReply::loggable() (an allow list). Context: resolution, reason, source, expires_at.
 * Live statuses are not logged (spec 0024). Never changes a payment status.
 */
class ZiinaAttemptExtractor implements AttemptExtractor
{
    public function extract(array $payload, array $context, Payment $payment): ?AttemptData
    {
        $state = (string) ($payload['status'] ?? '');
        $reference = (string) ($payload['id'] ?? '');
        $resolution = $context['resolution'] ?? null;
        $expiresAt = $context['expires_at'] ?? null;
        $expired = $state === 'canceled' && $expiresAt !== null && ! $expiresAt->isFuture();

        $status = match (true) {
            $state === 'completed' && $resolution === ZiinaIntent::RESOLUTION_PAID => 'succeeded',
            $state === 'completed' => 'failed',
            $state === 'failed', $expired => 'failed',
            $state === 'canceled' => 'cancelled',
            default => null,
        };

        if ($status === null || $reference === '') {
            return null;
        }

        $code = $payload['error_code'] ?? null;
        $reason = $context['reason']
            ?? ($expired ? 'Link expired' : ($payload['error_message'] ?? ($status === 'succeeded' ? null : $state)));
        $amount = $payload['amount'] ?? null;

        return new AttemptData(
            event: 'intent.'.$state,
            status: $status,
            eventKey: implode(':', [$reference, $state, $code, $resolution]),
            reference: $reference,
            errorCode: $code,
            reason: $reason,
            amount: $amount,
            currency: $payload['currency_code'] ?? null,
            amountReported: $amount !== null,
            response: $payload,
            source: (string) ($context['source'] ?? 'webhook'),
        );
    }
}
