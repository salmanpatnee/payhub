<?php

namespace App\Services\PaymentAttempts\Extractors;

use App\Models\Payment;
use App\Services\Paddle\PaddleWebhookPayload;
use App\Services\PaymentAttempts\AttemptData;
use App\Services\PaymentAttempts\AttemptExtractor;

/**
 * Payload: the decoded Paddle webhook body. Context: event_id, optional reason (amount_mismatch and the like).
 * Logs transaction.completed, transaction.paid, transaction.payment_failed, transaction.canceled and the
 * adjustment events; every read is defensive (spec 0019, AC-14). Never changes a payment status.
 */
class PaddleAttemptExtractor implements AttemptExtractor
{
    public function extract(array $payload, array $context, Payment $payment): ?AttemptData
    {
        $body = new PaddleWebhookPayload($payload);
        $event = (string) $body->eventType();

        $status = match ($event) {
            'transaction.completed', 'transaction.paid' => 'succeeded',
            'transaction.payment_failed' => 'failed',
            'transaction.canceled' => 'cancelled',
            'adjustment.created', 'adjustment.updated' => 'pending',
            default => null,
        };

        if ($status === null) {
            return null;
        }

        $reason = is_string($context['reason'] ?? null) ? $context['reason'] : null;

        // A success that was not accepted (amount mismatch, deleted or cancelled payment) is recorded as failed.
        if ($reason !== null && $status === 'succeeded') {
            $status = 'failed';
        }

        // Paddle sends both events for one payment; a plain label tells the two success rows apart (display only).
        if ($reason === null && $status === 'succeeded') {
            $reason = $event === 'transaction.paid'
                ? 'Payment captured (transaction.paid)'
                : 'Payment completed (transaction.completed)';
        }

        $eventId = (string) ($context['event_id'] ?? '');
        $amount = $body->isAdjustment() ? null : $body->total();
        $code = $body->lastPaymentErrorCode();

        return new AttemptData(
            event: $event,
            status: $status,
            eventKey: $eventId !== '' ? $eventId : null,
            reference: $body->transactionId(),
            errorCode: $code,
            reason: $reason,
            amount: $amount,
            currency: $body->isAdjustment() ? null : $body->currency(),
            amountReported: $amount !== null,
            response: array_filter([
                'transaction_id' => $body->transactionId(),
                'status' => $body->data()['status'] ?? null,
                'error_code' => $code,
            ], fn ($v) => $v !== null),
            occurredAt: $body->occurredAt(),
        );
    }
}
