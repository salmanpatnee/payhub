<?php

namespace App\Services\PaymentAttempts\Extractors;

use App\Models\Payment;
use App\Services\Dodo\DodoWebhookPayload;
use App\Services\PaymentAttempts\AttemptData;
use App\Services\PaymentAttempts\AttemptExtractor;

/**
 * Payload: the decoded Dodo webhook body. Context: webhook_id, optional reason (amount_mismatch).
 * Logs payment.succeeded, payment.failed and payment.cancelled; every read is defensive (spec 0017, AC-13).
 */
class DodoAttemptExtractor implements AttemptExtractor
{
    public function extract(array $payload, array $context, Payment $payment): ?AttemptData
    {
        $body = new DodoWebhookPayload($payload);
        $event = (string) $body->eventType();

        $status = match ($event) {
            'payment.succeeded' => 'succeeded',
            'payment.failed' => 'failed',
            'payment.cancelled' => 'cancelled',
            default => null,
        };

        if ($status === null) {
            return null;
        }

        $reason = is_string($context['reason'] ?? null) ? $context['reason'] : null;

        // A success that did not match the amount is recorded as failed, not as a success.
        if ($reason === 'amount_mismatch') {
            $status = 'failed';
        }

        $data = $body->data();
        $webhookId = (string) ($context['webhook_id'] ?? '');
        $amount = $body->totalAmount();
        $code = $data['error_code'] ?? null;
        $message = $reason ?? ($data['error_message'] ?? null);

        return new AttemptData(
            event: $event,
            status: $status,
            eventKey: $webhookId !== '' ? $webhookId : null,
            reference: $body->dodoPaymentId(),
            errorCode: is_string($code) ? $code : null,
            reason: is_string($message) ? $message : null,
            amount: $amount,
            currency: $body->currency(),
            amountReported: $amount !== null,
            response: array_filter([
                'payment_id' => $body->dodoPaymentId(),
                'status' => $data['status'] ?? null,
                'error_code' => $code,
                'error_message' => $data['error_message'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
            ], fn ($v) => $v !== null),
            occurredAt: $body->paidAt(),
        );
    }
}
