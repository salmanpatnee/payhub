<?php

namespace App\Http\Controllers;

use App\Enums\PaymentProvider;
use App\Models\Payment;
use App\Models\ZiinaIntent;
use App\Services\Ziina\ZiinaChargeResolver;
use App\Services\Ziina\ZiinaClient;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ziina redirect pay thread (spec 0024, AC-3, AC-4). The browser never sends an amount, currency or account,
 * and nothing here marks a payment paid: only ZiinaChargeResolver does.
 */
class ZiinaPaymentController extends Controller
{
    public function checkout(Payment $payment): JsonResponse
    {
        if (! $this->payable($payment)) {
            return $this->refuse('unavailable');
        }

        if (! $payment->consents()->exists()) {
            return response()->json(['message' => 'consent'], 422);
        }

        $lock = Cache::lock('ziina:checkout:'.$payment->id, (int) config('services.ziina.lock_seconds', 60));

        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            return $this->refuse('busy');
        }

        try {
            $payment->refresh()->load('ziinaAccount', 'brand');

            if (! $this->payable($payment)) {
                return $this->refuse('unavailable');
            }

            return $this->linkFor($payment);
        } finally {
            $lock->release();
        }
    }

    /** Polled after the client returns. Asks Ziina at most once every few seconds and returns the state only. */
    public function status(Payment $payment): JsonResponse
    {
        abort_unless($payment->provider === PaymentProvider::Ziina, 404);

        if ($payment->status === 'pending'
            && Cache::add('ziina:poll:'.$payment->id, 1, (int) config('services.ziina.poll_lookup_seconds', 5))) {
            $resolver = app(ZiinaChargeResolver::class);

            foreach ($payment->ziinaIntents()->openForLookup()->get() as $intent) {
                $resolver->resolve($intent, ZiinaChargeResolver::SOURCE_POLL);
            }

            $payment->refresh();
        }

        return response()->json(['state' => $this->state($payment)]);
    }

    private function state(Payment $payment): string
    {
        if ($payment->status === 'completed') {
            return 'completed';
        }

        if ($payment->status !== 'pending' || $payment->ziinaAccount?->is_active !== true) {
            return 'unavailable';
        }

        $latest = $payment->ziinaIntents()->latest('id')->first();

        $retry = $latest !== null
            && ($latest->isClosed() ? $latest->resolution === null : $latest->last_status === 'failed' && $this->reusable($latest, $payment));

        return $retry ? 'retry' : 'waiting';
    }

    /** Reuses the latest link while it can still be paid; a new one only once the old one is closed (AC-4). */
    private function linkFor(Payment $payment): JsonResponse
    {
        $latest = $payment->ziinaIntents()->latest('id')->first();

        if ($latest !== null && ! $latest->isClosed()) {
            if (app(ZiinaChargeResolver::class)->resolve($latest, ZiinaChargeResolver::SOURCE_CHECKOUT) !== true) {
                return $this->refuse('busy');
            }

            $latest->refresh();

            if ($payment->refresh()->status !== 'pending') {
                return $this->refuse('unavailable');
            }

            if (! $latest->isClosed()) {
                return in_array($latest->last_status, ['completed', 'pending'], true) || ! $this->reusable($latest, $payment)
                    ? $this->refuse('busy')
                    : response()->json(['url' => $latest->redirect_url]);
            }
        }

        return $this->createIntent($payment);
    }

    private function createIntent(Payment $payment): JsonResponse
    {
        $account = $payment->ziinaAccount;
        $expiresAt = now()->addMinutes((int) config('services.ziina.link_minutes', 60));
        $payUrl = route('pay.show', $payment);

        try {
            $reply = app()->make(ZiinaClient::class, ['apiKey' => $account->api_key])->createIntent(
                amount: (int) $payment->amount,
                currency: (string) $payment->currency,
                test: $account->is_test_mode,
                expiryMs: $expiresAt->getTimestampMs(),
                message: trim($payment->brand?->name.' #'.str_pad((string) $payment->reference_code, 6, '0', STR_PAD_LEFT)),
                successUrl: $payUrl.'?ziina_return=success',
                cancelUrl: $payUrl.'?ziina_return=cancel',
                failureUrl: $payUrl.'?ziina_return=failure',
            );
        } catch (Throwable $e) {
            // The key and reply bodies are never logged.
            Log::error('Ziina link could not be created', [
                'payment_id' => $payment->id,
                'ziina_account_id' => $account->id,
                'exception' => $e::class,
            ]);

            return response()->json(['message' => 'failed'], 502);
        }

        $payment->ziinaIntents()->create([
            'ziina_account_id' => $account->id,
            'intent_id' => $reply->id,
            'redirect_url' => $reply->redirectUrl,
            'amount' => (int) $payment->amount,
            'currency' => strtolower((string) $payment->currency),
            'expires_at' => $expiresAt,
            'is_test' => $account->is_test_mode,
            'last_status' => $reply->status,
            'ziina_account_ref' => $reply->accountRef,
        ]);

        return response()->json(['url' => $reply->redirectUrl]);
    }

    private function reusable(ZiinaIntent $intent, Payment $payment): bool
    {
        return $intent->is_test === $payment->ziinaAccount?->is_test_mode
            && $intent->expires_at->greaterThanOrEqualTo(now()->addMinutes((int) config('services.ziina.min_reuse_minutes', 5)));
    }

    private function payable(Payment $payment): bool
    {
        return $payment->provider === PaymentProvider::Ziina
            && $payment->status === 'pending'
            && $payment->ziinaAccount?->is_active === true;
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 409);
    }
}
