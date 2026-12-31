<?php

namespace App\Services\Ziina;

use App\Enums\PaymentProvider;
use App\Jobs\SendPaymentNotification;
use App\Models\Payment;
use App\Models\ZiinaIntent;
use App\Services\PaymentAttempts\PaymentAttemptLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * The only code allowed to set a Ziina payment's status (spec 0024, AC-5, AC-6, AC-9, AC-14).
 *
 * The webhook, the return page and the sweep only trigger this. It asks Ziina about one saved intent and
 * completes the payment only on `completed` with the exact amount and currency of the PayHub record.
 */
class ZiinaChargeResolver
{
    public const SOURCE_WEBHOOK = 'webhook';

    public const SOURCE_POLL = 'poll';

    public const SOURCE_SWEEP = 'sweep';

    public const SOURCE_CHECKOUT = 'checkout';

    /**
     * Look up one intent. True when Ziina answered and the result was applied, false when the lookup failed,
     * null when another lookup holds the lock (it runs once more for us).
     */
    public function resolve(ZiinaIntent $intent, string $source): ?bool
    {
        $lock = Cache::lock('ziina:resolve:'.$intent->payment_id, (int) config('services.ziina.lock_seconds', 60));

        if (! $lock->get()) {
            Cache::put('ziina:recheck:'.$intent->id, 1, 60);

            return null;
        }

        try {
            $result = $this->lookup($intent->id, $source);

            if (Cache::pull('ziina:recheck:'.$intent->id)) {
                $result = $this->lookup($intent->id, $source);
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function lookup(int $intentKey, string $source): bool
    {
        $intent = ZiinaIntent::with(['ziinaAccount', 'payment.brand'])->find($intentKey);
        $account = $intent?->ziinaAccount;

        if ($intent === null || $account === null || $intent->payment === null) {
            return false;
        }

        try {
            $reply = app()->make(ZiinaClient::class, ['apiKey' => $account->api_key])->getIntent($intent->intent_id);
        } catch (RequestException|ConnectionException|UnexpectedValueException $e) {
            Log::warning('Ziina lookup failed', $this->context($intent, $source) + [
                'http_status' => $e instanceof RequestException ? $e->response->status() : null,
                'exception' => $e::class,
            ]);

            // Counts as a check, so an old link is not asked about on every sweep.
            $intent->update(['checked_at' => now()]);

            return false;
        }

        $expiredFailed = $reply->status === 'failed'
            && $intent->expires_at->lessThanOrEqualTo(now()->subMinutes((int) config('services.ziina.failed_close_minutes', 5)));

        $intent->update([
            'last_status' => $expiredFailed ? ZiinaIntent::STATUS_EXPIRED_FAILED : $reply->status,
            'checked_at' => now(),
        ]);

        match ($reply->status) {
            'completed' => $this->handleCompleted($intent, $reply, $source),
            'failed', 'canceled' => $this->log($intent, $reply, $source),
            default => null,
        };

        return true;
    }

    private function handleCompleted(ZiinaIntent $intent, ZiinaIntentReply $reply, string $source): void
    {
        // Already decided: a repeated message changes nothing.
        if ($intent->resolution !== null) {
            return;
        }

        $payment = $intent->payment->refresh();

        if ($intent->is_test && ! $intent->ziinaAccount->is_test_mode) {
            $this->finish($intent, $reply, $source, ZiinaIntent::RESOLUTION_TEST_IGNORED, 'A test link was paid after the account was switched to real mode.', 'warning');

            return;
        }

        if ($payment->trashed()
            || $payment->status === 'cancelled'
            || $payment->provider !== PaymentProvider::Ziina
            || (int) $payment->ziina_account_id !== (int) $intent->ziina_account_id) {
            $this->finish($intent, $reply, $source, ZiinaIntent::RESOLUTION_NOT_PAYABLE, 'Paid on Ziina, but this payment can no longer take it.', 'error');

            return;
        }

        if ($reply->amount !== (int) $payment->amount || $reply->currency !== strtolower((string) $payment->currency)) {
            $this->finish($intent, $reply, $source, ZiinaIntent::RESOLUTION_MISMATCH, 'The amount or currency does not match this payment.', 'error');

            return;
        }

        $updated = DB::transaction(fn () => Payment::whereKey($payment->id)
            ->where('status', 'pending')
            ->update(['status' => 'completed', 'paid_at' => now(), 'ziina_intent_id' => $intent->intent_id]));

        if ($updated === 0) {
            $payment->refresh();

            if ($payment->status === 'completed' && $payment->ziina_intent_id !== $intent->intent_id) {
                $this->finish($intent, $reply, $source, ZiinaIntent::RESOLUTION_DUPLICATE, 'A second payment was made. Refund it in Ziina.', 'warning');
            } elseif ($payment->status !== 'completed') {
                $this->finish($intent, $reply, $source, ZiinaIntent::RESOLUTION_NOT_PAYABLE, 'Paid on Ziina, but this payment can no longer take it.', 'error');
            }

            return;
        }

        $intent->update(['resolution' => ZiinaIntent::RESOLUTION_PAID]);
        SendPaymentNotification::dispatch($payment->fresh());
        $this->log($intent, $reply, $source);
    }

    /** Sets a resolution once, logs it and raises one Sentry alert. The payment status is left alone. */
    private function finish(ZiinaIntent $intent, ZiinaIntentReply $reply, string $source, string $resolution, string $reason, string $level): void
    {
        $intent->update(['resolution' => $resolution]);

        app(ZiinaSentry::class)->capture($resolution, $this->context($intent, $source), $level);

        $this->log($intent, $reply, $source, $reason);
    }

    private function log(ZiinaIntent $intent, ZiinaIntentReply $reply, string $source, ?string $reason = null): void
    {
        app(PaymentAttemptLogger::class)->record(PaymentProvider::Ziina, $intent->payment, $reply->loggable(), [
            'resolution' => $intent->resolution,
            'reason' => $reason,
            'source' => $source,
            'expires_at' => $intent->expires_at,
            'allow_trashed' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function context(ZiinaIntent $intent, string $source): array
    {
        return [
            'payment_id' => $intent->payment_id,
            'ziina_account_id' => $intent->ziina_account_id,
            'ziina_intent_id' => $intent->intent_id,
            'source' => $source,
        ];
    }
}
