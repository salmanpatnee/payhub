<?php

namespace App\Jobs;

use App\Enums\PaymentProvider;
use App\Models\Payment;
use App\Models\ProcessedPaddleEvent;
use App\Services\Paddle\PaddleSentry;
use App\Services\Paddle\PaddleWebhookPayload;
use App\Services\PaymentAttempts\PaymentAttemptLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only code allowed to set a Paddle payment to `completed` (spec 0019, AC-12, AC-13, AC-14).
 *
 * Run with dispatchSync from the webhook route: if it throws, the dedupe row rolls back with the
 * status update and the route answers 500, so Paddle's retry is processed.
 */
class HandlePaddleWebhookJob implements ShouldQueue
{
    use Queueable;

    private const LOGGED_EVENTS = [
        'transaction.completed', 'transaction.paid', 'transaction.payment_failed', 'transaction.canceled',
        'adjustment.created', 'adjustment.updated',
    ];

    public function __construct(
        public readonly int $paddleAccountId,
        public readonly string $eventId,
        public readonly string $rawBody,
    ) {}

    public function handle(?PaymentAttemptLogger $logger = null, ?PaddleSentry $sentry = null): void
    {
        $logger ??= app(PaymentAttemptLogger::class);
        $sentry ??= app(PaddleSentry::class);

        $payload = PaddleWebhookPayload::fromRawBody($this->rawBody);

        if ($payload === null) {
            Log::error('Paddle webhook body is not JSON', ['event_id' => $this->eventId, 'paddle_account_id' => $this->paddleAccountId]);

            return;
        }

        $eventType = $payload->eventType() ?? 'unknown';

        /** @var array{duplicate: bool, payment: ?Payment, completed: ?Payment, reason: ?string} $outcome */
        $outcome = DB::transaction(function () use ($payload, $eventType, $sentry): array {
            // Dedupe in the same transaction as the status update: a failed job rolls the row back.
            $inserted = ProcessedPaddleEvent::query()->insertOrIgnore([
                'event_id' => $this->eventId,
                'event_type' => $eventType,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return ['duplicate' => true, 'payment' => null, 'completed' => null, 'reason' => null];
            }

            if (! in_array($eventType, self::LOGGED_EVENTS, true)) {
                // Every other event: log only.
                Log::info('Paddle webhook ignored', ['event_type' => $eventType, 'event_id' => $this->eventId]);

                return ['duplicate' => false, 'payment' => null, 'completed' => null, 'reason' => null];
            }

            $payment = $this->findPayment($payload);

            if ($payment === null) {
                if ($eventType === 'transaction.completed') {
                    Log::error('Paddle transaction.completed for an unknown PayHub payment', ['event_id' => $this->eventId, 'paddle_account_id' => $this->paddleAccountId]);
                    $sentry->capture('payment_not_found', ['event_id' => $this->eventId, 'paddle_account_id' => $this->paddleAccountId]);
                }

                return ['duplicate' => false, 'payment' => null, 'completed' => null, 'reason' => null];
            }

            if ($eventType !== 'transaction.completed') {
                // Paid, failed, canceled and adjustment events never change Payment.status; they only get an
                // attempt row, and only for a payment of this account.
                $own = $payment->provider === PaymentProvider::Paddle && (int) $payment->paddle_account_id === $this->paddleAccountId;

                return ['duplicate' => false, 'payment' => $own ? $payment : null, 'completed' => null, 'reason' => null];
            }

            return $this->handleCompleted($payload, $payment, $sentry);
        });

        if ($outcome['duplicate']) {
            return;
        }

        $this->logAttempt($eventType, $outcome['payment'], $outcome['reason'], $logger);

        if ($outcome['completed'] !== null) {
            SendPaymentNotification::dispatch($outcome['completed'])->afterResponse();
        }
    }

    /** Finds the payment by custom data UUID, else by the event's transaction id. Soft deleted payments are included. */
    private function findPayment(PaddleWebhookPayload $payload): ?Payment
    {
        $uuid = $payload->paymentUuid();
        $payment = $uuid !== null
            ? Payment::withTrashed()->where('uuid', $uuid)->lockForUpdate()->first()
            : null;

        if ($payment === null && ($transactionId = $payload->transactionId()) !== null) {
            $payment = Payment::withTrashed()->where('paddle_transaction_id', $transactionId)->lockForUpdate()->first();
        }

        return $payment;
    }

    /** @return array{duplicate: bool, payment: ?Payment, completed: ?Payment, reason: ?string} */
    private function handleCompleted(PaddleWebhookPayload $payload, Payment $payment, PaddleSentry $sentry): array
    {
        $context = [
            'payment_id' => $payment->id,
            'paddle_transaction_id' => $payload->transactionId(),
            'paddle_account_id' => $this->paddleAccountId,
            'event_id' => $this->eventId,
        ];
        $none = ['duplicate' => false, 'payment' => $payment, 'completed' => null, 'reason' => null];

        if ($payment->provider !== PaymentProvider::Paddle || (int) $payment->paddle_account_id !== $this->paddleAccountId) {
            Log::error('Paddle transaction.completed belongs to another account or provider', $context);
            $sentry->capture('wrong_account', $context);

            return ['payment' => null] + $none;
        }

        if ($payment->trashed()) {
            // Never completed or restored: the client paid for a deleted payment, so an operator must refund it.
            Log::error('Paddle transaction.completed for a deleted payment', $context);
            $sentry->capture('payment_deleted', $context);

            return ['reason' => 'payment_deleted'] + $none;
        }

        if ($payload->total() !== (int) $payment->amount || $payload->currency() !== strtolower((string) $payment->currency)) {
            Log::error('Paddle transaction.completed amount or currency mismatch', $context + [
                'event_amount' => $payload->total(),
                'event_currency' => $payload->currency(),
                'payment_amount' => (int) $payment->amount,
                'payment_currency' => $payment->currency,
            ]);
            $sentry->capture('amount_mismatch', $context);

            return ['reason' => 'amount_mismatch'] + $none;
        }

        if ($payment->status === 'cancelled') {
            Log::error('Paddle transaction.completed for a cancelled payment', $context);
            $sentry->capture('payment_cancelled', $context);

            return ['reason' => 'payment_cancelled'] + $none;
        }

        if ($payment->status === 'completed') {
            if ($payment->paddle_transaction_id !== null && $payment->paddle_transaction_id !== $payload->transactionId()) {
                Log::error('Second Paddle success with a different transaction id for a completed payment', $context + [
                    'recorded_paddle_transaction_id' => $payment->paddle_transaction_id,
                ]);
                // Possibly a double charge on one payment: tell Sentry, not just the log.
                $sentry->capture('duplicate_success', $context + ['recorded_paddle_transaction_id' => $payment->paddle_transaction_id]);
            }

            return $none;
        }

        $updated = Payment::where('id', $payment->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'completed',
                // Laravel stores a Carbon clock time as it is, so convert from UTC to the app timezone first.
                'paid_at' => $payload->occurredAt()?->setTimezone(config('app.timezone')) ?? now(),
            ]);

        if ($updated === 0) {
            return $none;
        }

        return ['completed' => $payment->fresh(['brand', 'paddleAccount'])] + $none;
    }

    /**
     * Diagnostic log (spec 0016), after the dedupe transaction has committed. Never throws, never changes
     * a status. Late events for a completed or deleted payment are logged too.
     */
    private function logAttempt(string $eventType, ?Payment $payment, ?string $reason, PaymentAttemptLogger $logger): void
    {
        if ($payment === null || ! in_array($eventType, self::LOGGED_EVENTS, true)) {
            return;
        }

        try {
            $body = json_decode($this->rawBody, true);
            $context = ['event_id' => $this->eventId, 'allow_trashed' => true];

            if ($reason !== null) {
                $context['reason'] = $reason;
            }

            $logger->record(PaymentProvider::Paddle, $payment, is_array($body) ? $body : [], $context);
        } catch (\Throwable $e) {
            Log::warning('Paddle attempt log failed', ['event_id' => $this->eventId, 'error' => $e->getMessage()]);
        }
    }
}
