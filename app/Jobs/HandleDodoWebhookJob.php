<?php

namespace App\Jobs;

use App\Enums\PaymentProvider;
use App\Models\Payment;
use App\Models\ProcessedDodoEvent;
use App\Services\Dodo\DodoSentry;
use App\Services\Dodo\DodoWebhookPayload;
use App\Services\PaymentAttempts\PaymentAttemptLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only code allowed to set a Dodo payment to `completed` (spec 0017, AC-12, AC-13).
 *
 * Run with dispatchSync from the webhook route: if it throws, the dedupe row rolls back with the
 * status update and the route answers 500, so Dodo's retry is processed.
 */
class HandleDodoWebhookJob implements ShouldQueue
{
    use Queueable;

    private const LOGGED_EVENTS = ['payment.succeeded', 'payment.failed', 'payment.cancelled'];

    public function __construct(
        public readonly int $dodoAccountId,
        public readonly string $webhookId,
        public readonly string $rawBody,
    ) {}

    public function handle(?PaymentAttemptLogger $logger = null, ?DodoSentry $sentry = null): void
    {
        $logger ??= app(PaymentAttemptLogger::class);
        $sentry ??= app(DodoSentry::class);

        $payload = DodoWebhookPayload::fromRawBody($this->rawBody);

        if ($payload === null) {
            Log::error('Dodo webhook body is not JSON', ['webhook_id' => $this->webhookId, 'dodo_account_id' => $this->dodoAccountId]);

            return;
        }

        $eventType = $payload->eventType() ?? 'unknown';

        /** @var array{duplicate: bool, payment: ?Payment, completed: ?Payment, reason: ?string} $outcome */
        $outcome = DB::transaction(function () use ($payload, $eventType, $sentry): array {
            // Dedupe in the same transaction as the status update: a failed job rolls the row back.
            $inserted = ProcessedDodoEvent::query()->insertOrIgnore([
                'webhook_id' => $this->webhookId,
                'event_type' => $eventType,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return ['duplicate' => true, 'payment' => null, 'completed' => null, 'reason' => null];
            }

            if (! in_array($eventType, self::LOGGED_EVENTS, true)) {
                // payment.processing and every other event: log only.
                Log::info('Dodo webhook ignored', ['event_type' => $eventType, 'webhook_id' => $this->webhookId]);

                return ['duplicate' => false, 'payment' => null, 'completed' => null, 'reason' => null];
            }

            $payment = $this->findPayment($payload);

            if ($payment === null) {
                if ($eventType === 'payment.succeeded') {
                    Log::error('Dodo payment.succeeded for an unknown PayHub payment', ['webhook_id' => $this->webhookId, 'dodo_account_id' => $this->dodoAccountId]);
                    $sentry->capture('payment_not_found', ['webhook_id' => $this->webhookId, 'dodo_account_id' => $this->dodoAccountId]);
                }

                return ['duplicate' => false, 'payment' => null, 'completed' => null, 'reason' => null];
            }

            if ($eventType !== 'payment.succeeded') {
                // Failed and cancelled never change Payment.status; they only get an attempt row,
                // and only for a payment of this account.
                $own = $payment->provider === PaymentProvider::Dodo && (int) $payment->dodo_account_id === $this->dodoAccountId;

                return ['duplicate' => false, 'payment' => $own ? $payment : null, 'completed' => null, 'reason' => null];
            }

            return $this->handleSucceeded($payload, $payment, $sentry);
        });

        if ($outcome['duplicate']) {
            return;
        }

        $this->logAttempt($payload, $eventType, $outcome['payment'], $outcome['reason'], $logger);

        if ($outcome['completed'] !== null) {
            SendPaymentNotification::dispatch($outcome['completed'])->afterResponse();
        }
    }

    /** Finds the payment by metadata UUID, else by the event's session id. Soft deleted payments are included. */
    private function findPayment(DodoWebhookPayload $payload): ?Payment
    {
        $uuid = $payload->paymentUuid();
        $payment = $uuid !== null
            ? Payment::withTrashed()->where('uuid', $uuid)->lockForUpdate()->first()
            : null;

        if ($payment === null && ($sessionId = $payload->sessionId()) !== null) {
            $payment = Payment::withTrashed()->where('dodo_session_id', $sessionId)->lockForUpdate()->first();
        }

        return $payment;
    }

    /** @return array{duplicate: bool, payment: ?Payment, completed: ?Payment, reason: ?string} */
    private function handleSucceeded(DodoWebhookPayload $payload, Payment $payment, DodoSentry $sentry): array
    {
        $context = [
            'payment_id' => $payment->id,
            'dodo_payment_id' => $payload->dodoPaymentId(),
            'dodo_account_id' => $this->dodoAccountId,
            'webhook_id' => $this->webhookId,
        ];
        $none = ['duplicate' => false, 'payment' => $payment, 'completed' => null, 'reason' => null];

        if ($payment->provider !== PaymentProvider::Dodo || (int) $payment->dodo_account_id !== $this->dodoAccountId) {
            Log::error('Dodo payment.succeeded belongs to another account or provider', $context);
            $sentry->capture('wrong_account', $context);

            return ['payment' => null] + $none;
        }

        if ($payment->trashed()) {
            // Never completed or restored: the client paid for a deleted payment, so an operator must refund it.
            Log::error('Dodo payment.succeeded for a deleted payment', $context);
            $sentry->capture('payment_deleted', $context);

            return $none;
        }

        if ($payload->totalAmount() !== (int) $payment->amount || $payload->currency() !== strtolower((string) $payment->currency)) {
            Log::error('Dodo payment.succeeded amount or currency mismatch', $context + [
                'event_amount' => $payload->totalAmount(),
                'event_currency' => $payload->currency(),
                'payment_amount' => (int) $payment->amount,
                'payment_currency' => $payment->currency,
            ]);
            $sentry->capture('amount_mismatch', $context);

            return ['reason' => 'amount_mismatch'] + $none;
        }

        if ($payment->status === 'cancelled') {
            Log::error('Dodo payment.succeeded for a cancelled payment', $context);
            $sentry->capture('payment_cancelled', $context);

            return $none;
        }

        if ($payment->status === 'completed') {
            if ($payment->dodo_payment_id !== null && $payment->dodo_payment_id !== $payload->dodoPaymentId()) {
                Log::error('Second Dodo success with a different Dodo payment id for a completed payment', $context + [
                    'recorded_dodo_payment_id' => $payment->dodo_payment_id,
                ]);
                // Possibly a double charge on one payment: tell Sentry, not just the log.
                $sentry->capture('duplicate_success', $context + ['recorded_dodo_payment_id' => $payment->dodo_payment_id]);
            }

            return $none;
        }

        $updated = Payment::where('id', $payment->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'completed',
                // Laravel stores a Carbon clock time as it is, so convert from UTC to the app timezone first.
                'paid_at' => $payload->paidAt()?->setTimezone(config('app.timezone')) ?? now(),
                'dodo_payment_id' => $payload->dodoPaymentId(),
            ]);

        if ($updated === 0) {
            return $none;
        }

        return ['completed' => $payment->fresh(['brand', 'dodoAccount'])] + $none;
    }

    /**
     * Diagnostic log (spec 0016), after the dedupe transaction has committed. Never throws, never changes
     * a status. Late events for a completed or deleted payment are logged too.
     */
    private function logAttempt(DodoWebhookPayload $payload, string $eventType, ?Payment $payment, ?string $reason, PaymentAttemptLogger $logger): void
    {
        if ($payment === null || ! in_array($eventType, self::LOGGED_EVENTS, true)) {
            return;
        }

        try {
            $body = json_decode($this->rawBody, true);
            $context = ['webhook_id' => $this->webhookId, 'allow_trashed' => true];

            if ($reason === null && $payment->trashed() && $eventType === 'payment.succeeded') {
                $reason = 'payment_deleted';
            }

            if ($reason !== null) {
                $context['reason'] = $reason;
            }

            $logger->record(PaymentProvider::Dodo, $payment, is_array($body) ? $body : [], $context);
        } catch (\Throwable $e) {
            Log::warning('Dodo attempt log failed', ['webhook_id' => $this->webhookId, 'error' => $e->getMessage()]);
        }
    }
}
