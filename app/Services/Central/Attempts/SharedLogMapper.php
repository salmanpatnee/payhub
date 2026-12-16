<?php

namespace App\Services\Central\Attempts;

use App\Models\Payment;
use App\Models\PaymentAttempt;

/**
 * Stripe, Revolut, Square, Viva, Whop, Clover, Dodo and Paddle (shared payment_attempts, spec 0016).
 */
class SharedLogMapper implements AttemptMapper
{
    use MapsAttempts;

    public function attempts(Payment $payment, int $cap): array
    {
        $query = PaymentAttempt::query()->where('payment_id', $payment->id);
        $total = (clone $query)->count();

        $rows = $query->orderByDesc('occurred_at')->orderByDesc('id')->limit($cap)->get()
            ->map(function (PaymentAttempt $attempt): array {
                $status = match ($attempt->status) {
                    'succeeded' => CentralAttemptLabels::SUCCEEDED,
                    'failed' => CentralAttemptLabels::FAILED,
                    'cancelled' => CentralAttemptLabels::CANCELLED,
                    'pending' => CentralAttemptLabels::PENDING,
                    default => CentralAttemptLabels::UNCLEAR,
                };

                return $this->row($attempt->occurred_at, $status, CentralAttemptLabels::generic($status));
            })->all();

        return ['total' => $total, 'rows' => $rows];
    }
}
