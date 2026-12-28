<?php

namespace App\Services\Square;

use App\Enums\PaymentProvider;
use App\Models\Payment;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Scheduled backstop: a synchronous CreatePayment call that failed with a network error,
 * timeout or 5xx (not a clean decline) leaves square_payment_id unset and nothing to
 * correlate a later payment.updated webhook against. Looks again at pending Square payments
 * whose charge call started between a couple of minutes and 72 hours ago and that were not
 * checked recently. Read only, never creates a charge, works with the sync queue.
 */
class SquareStalePaymentSweep
{
    public function __invoke(): void
    {
        $resolver = app(SquareChargeResolver::class);

        $minAge = (int) config('services.square.min_age_seconds', 120);
        $gap = (int) config('services.square.lookup_gap_seconds', 300);
        $window = (int) config('services.square.sweep_hours', 72);

        $due = Payment::query()
            ->where('provider', PaymentProvider::Square->value)
            ->where('status', 'pending')
            ->whereNotNull('square_charge_started_at')
            ->where('square_charge_started_at', '<=', now()->subSeconds($minAge))
            ->where('square_charge_started_at', '>=', now()->subHours($window))
            ->where(fn ($query) => $query
                ->whereNull('square_last_lookup_at')
                ->orWhere('square_last_lookup_at', '<=', now()->subSeconds($gap)))
            ->get();

        foreach ($due as $payment) {
            try {
                $resolver->resolve($payment, SquareChargeResolver::SOURCE_SWEEP);
            } catch (Throwable $e) {
                // One bad payment never stops the others.
                Log::warning('Square sweep failed for a payment', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);
            }
        }

        $stuck = Payment::query()
            ->where('provider', PaymentProvider::Square->value)
            ->where('status', 'pending')
            ->whereNotNull('square_charge_started_at')
            ->where('square_charge_started_at', '<', now()->subHours($window))
            ->count();

        if ($stuck > 0) {
            Log::warning('Square payments are still pending past the sweep window', ['count' => $stuck]);
        }
    }
}
