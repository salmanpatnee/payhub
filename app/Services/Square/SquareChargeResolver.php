<?php

namespace App\Services\Square;

use App\Enums\PaymentProvider;
use App\Jobs\SendPaymentNotification;
use App\Models\Payment;
use App\Services\PaymentAttempts\PaymentAttemptLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Square\Environments;
use Square\Exceptions\SquareApiException;
use Square\Exceptions\SquareException;
use Square\Payments\Requests\GetPaymentsRequest;
use Square\Payments\Requests\ListPaymentsRequest;
use Square\SquareClient;
use Square\Types\Payment as SquarePaymentType;

/**
 * Backstop for a Square charge whose synchronous CreatePayment call failed with a network
 * error, timeout or 5xx — square_payment_id never got saved, so payment.updated has nothing
 * to correlate against and the payment is stuck pending forever. This is the only code
 * allowed to resolve such a payment outside the webhook (mirrors KurvChargeResolver and the
 * same guarded update HandleSquareWebhookJob uses, so a sweep-driven update behaves exactly
 * like a webhook-driven one).
 *
 * Two lookup paths:
 *  - square_payment_id known (the create call succeeded but the webhook never arrived): one
 *    cheap GetPayment by id.
 *  - square_payment_id null (the confirmed bug): page ListPayments by location and a time
 *    window anchored on square_charge_started_at, match client-side on referenceId. Square
 *    has no search-by-reference endpoint at all.
 *
 * Read only. Never creates a charge. Never trusts anything but Square's own API response.
 */
class SquareChargeResolver
{
    public const SOURCE_SWEEP = 'sweep';

    /**
     * Run one lookup for the payment. Returns the Square payment id found and applied, or
     * null when nothing was found, nothing to do, or another lookup holds the lock (a
     * recheck is queued for the holder, same pattern as Kurv).
     */
    public function resolve(Payment $payment, string $source): ?string
    {
        $lock = Cache::lock('square:lookup:'.$payment->id, (int) config('services.square.lock_seconds', 60));

        if (! $lock->get()) {
            Cache::put('square:recheck:'.$payment->id, 1, 60);

            return null;
        }

        try {
            $result = $this->lookup($payment->id, $source);

            if (Cache::pull('square:recheck:'.$payment->id)) {
                $result = $this->lookup($payment->id, $source) ?? $result;
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function lookup(int $paymentId, string $source): ?string
    {
        $payment = Payment::with('squareAccount')->find($paymentId);

        if ($payment === null || $payment->status !== 'pending' || $payment->square_charge_started_at === null) {
            return null;
        }

        $account = $payment->squareAccount;

        if ($account === null) {
            Log::warning('Square sweep: payment has no account', ['payment_id' => $payment->id]);

            return null;
        }

        // Counts even on an errored lookup, same reasoning as Kurv's square_last_lookup_at.
        Payment::whereKey($payment->id)->update(['square_last_lookup_at' => now()]);

        $client = app()->make(SquareClient::class, [
            'token' => $account->access_token,
            'options' => ['baseUrl' => $account->environment === 'production'
                ? Environments::Production->value
                : Environments::Sandbox->value],
        ]);

        $found = $payment->square_payment_id !== null
            ? $this->lookupById($client, $payment)
            : $this->lookupByReference($client, $payment, $account->location_id);

        if ($found === null) {
            return null;
        }

        return $this->apply($payment, $found, $source);
    }

    /** Cheap path: square_payment_id was saved (the create call succeeded) but the webhook never arrived. */
    private function lookupById(SquareClient $client, Payment $payment): ?SquarePaymentType
    {
        try {
            $response = $client->payments->get(new GetPaymentsRequest(['paymentId' => $payment->square_payment_id]));
        } catch (SquareApiException|SquareException $e) {
            Log::warning('Square sweep: GetPayment failed', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            return null;
        }

        return $response->getPayment();
    }

    /**
     * The confirmed bug path: no payment id was ever saved. Square has no search-by-reference
     * endpoint (ListPaymentsRequest has no referenceId field, and there is no SearchPayments
     * endpoint), so this pages ListPayments by location and a time window and matches
     * client-side on referenceId === formattedReferenceCode(), sanity-checking amount and
     * currency before ever trusting a match.
     */
    private function lookupByReference(SquareClient $client, Payment $payment, ?string $locationId): ?SquarePaymentType
    {
        $startedAt = $payment->square_charge_started_at;

        if ($startedAt === null || $locationId === null) {
            return null;
        }

        $request = new ListPaymentsRequest([
            'locationId' => $locationId,
            'beginTime' => $startedAt->copy()->subMinutes(5)->toIso8601String(), // clock-skew slack
            // Bounded to the charge attempt, not now(): a payment Square created in response to our
            // own call cannot appear outside this window, so this must not grow on every sweep pass.
            'endTime' => $startedAt->copy()->addMinutes(10)->toIso8601String(),
            'sortOrder' => 'ASC',
            'total' => $payment->amount, // Square's exact total_money filter, narrows server-side
        ]);

        $reference = $payment->formattedReferenceCode();

        try {
            foreach ($client->payments->list($request) as $squarePayment) {
                if ($squarePayment->getReferenceId() !== $reference) {
                    continue;
                }

                if (! $this->amountMatches($squarePayment, $payment)) {
                    Log::error('Square sweep: reference matched but amount or currency did not', [
                        'payment_id' => $payment->id,
                        'square_payment_id' => $squarePayment->getId(),
                    ]);

                    continue; // never trust a mismatched amount — keep scanning, a true match may follow
                }

                return $squarePayment;
            }
        } catch (SquareApiException|SquareException $e) {
            Log::warning('Square sweep: ListPayments failed', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            return null;
        }

        return null;
    }

    private function amountMatches(SquarePaymentType $squarePayment, Payment $payment): bool
    {
        $money = $squarePayment->getAmountMoney();

        return $money !== null
            && $money->getAmount() === (int) $payment->amount
            && strtoupper((string) $money->getCurrency()) === strtoupper((string) $payment->currency);
    }

    /**
     * Apply a definitive Square outcome (COMPLETED/FAILED/CANCELED) to the payment — the same
     * guarded update HandleSquareWebhookJob uses, so a sweep can never clobber an
     * already-settled row or double-notify. A pending/unrecognized Square status is a no-op.
     */
    private function apply(Payment $payment, SquarePaymentType $squarePayment, string $source): ?string
    {
        $squarePaymentId = $squarePayment->getId();
        $status = $squarePayment->getStatus();

        if ($squarePaymentId === null) {
            return null;
        }

        // Close the gap for every future webhook/sweep on this row, regardless of status.
        if ($payment->square_payment_id === null) {
            Payment::whereKey($payment->id)->update(['square_payment_id' => $squarePaymentId]);
        }

        $updated = match ($status) {
            'COMPLETED' => DB::transaction(fn () => Payment::where('id', $payment->id)
                ->whereIn('status', ['pending', 'failed'])
                ->update(['status' => 'completed', 'paid_at' => now(), 'square_payment_id' => $squarePaymentId])),
            'FAILED' => Payment::where('id', $payment->id)->where('status', 'pending')
                ->update(['status' => 'failed', 'square_payment_id' => $squarePaymentId]),
            'CANCELED' => Payment::where('id', $payment->id)->whereIn('status', ['pending', 'failed'])
                ->update(['status' => 'cancelled', 'square_payment_id' => $squarePaymentId]),
            default => 0,
        };

        if ($updated > 0 && $status === 'COMPLETED') {
            SendPaymentNotification::dispatch($payment->fresh());
        }

        if (in_array($status, ['COMPLETED', 'FAILED', 'CANCELED'], true)) {
            $this->log($payment, $squarePayment, $status, $source);
        }

        return $squarePaymentId;
    }

    /**
     * One payment_attempts row per discovered outcome, reusing SquareAttemptExtractor's
     * existing webhook-shaped branch exactly as the webhook controller does. A synthetic but
     * stable event_id lets the table's own unique(provider, event_key) dedupe repeated sweep
     * passes finding the same outcome, same as a replayed real webhook.
     */
    private function log(Payment $payment, SquarePaymentType $squarePayment, string $status, string $source): void
    {
        $money = $squarePayment->getAmountMoney();

        app(PaymentAttemptLogger::class)->record(
            PaymentProvider::Square,
            $payment->fresh(),
            array_filter([
                'id' => $squarePayment->getId(),
                'status' => $status,
                'reference_id' => $squarePayment->getReferenceId(),
                'amount_money' => $money !== null ? ['amount' => $money->getAmount(), 'currency' => $money->getCurrency()] : null,
            ], fn ($v) => $v !== null),
            [
                'event_id' => 'sweep:'.$squarePayment->getId().':'.$status,
                'created_at' => $squarePayment->getCreatedAt(),
                'source' => $source,
            ],
        );
    }
}
