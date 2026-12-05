<?php

namespace App\Http\Controllers;

use App\Enums\PaymentProvider;
use App\Models\Payment;
use App\Services\Dodo\DodoClient;
use App\Services\Dodo\DodoSessionGuard;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dodo hosted checkout pay thread (spec 0017, AC-6, AC-7, AC-10).
 *
 * The server creates one Dodo checkout session per payment from the amount on the Payment record.
 * The browser never sends an amount, currency, product or account, and nothing here marks a payment
 * paid: only the signed webhook does (HandleDodoWebhookJob).
 */
class DodoPaymentController extends Controller
{
    public function checkout(Payment $payment, DodoSessionGuard $guard): JsonResponse
    {
        $payment->loadMissing('dodoAccount');

        if (! $this->payable($payment)) {
            return $this->unprocessable();
        }

        $lock = Cache::lock('dodo:checkout:'.$payment->id, (int) config('services.dodo.lock_seconds', 60));

        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'busy'], 409);
        }

        try {
            // A caller that waited for the lock reads the payment and its session again first.
            $payment->refresh()->loadMissing('dodoAccount');

            if (! $this->payable($payment)) {
                return $this->unprocessable();
            }

            if ($guard->isLive($payment)) {
                // Reuse the saved link, unless a payment already failed on it (Dodo then shows "Payment Failed"
                // and will not take a new try on that session) or one is in flight.
                $outcome = $guard->liveSessionOutcome($payment);

                if ($outcome === 'waiting') {
                    return response()->json(['state' => 'waiting']);
                }

                if ($outcome === 'reuse') {
                    return response()->json(['url' => $payment->dodo_checkout_url]);
                }

                return $this->createSession($payment);
            }

            if ($payment->dodo_session_id !== null) {
                $state = $guard->check($payment);

                if ($state === DodoSessionGuard::IN_FLIGHT) {
                    return response()->json(['state' => 'waiting']);
                }

                if ($state !== DodoSessionGuard::FREE) {
                    return response()->json(['message' => 'failed'], 502);
                }
            }

            return $this->createSession($payment);
        } finally {
            $lock->release();
        }
    }

    /** Polled by the waiting state. Reads Payment.status only, never calls Dodo. */
    public function status(Payment $payment): JsonResponse
    {
        abort_unless($payment->provider === PaymentProvider::Dodo, 404);

        return response()->json([
            'state' => $payment->trashed() ? 'unavailable' : match ($payment->status) {
                'completed' => 'completed',
                'pending' => 'waiting',
                default => 'unavailable',
            },
        ]);
    }

    private function payable(Payment $payment): bool
    {
        $account = $payment->dodoAccount;

        return $payment->provider === PaymentProvider::Dodo
            && ! $payment->trashed()
            && $payment->status === 'pending'
            && $account !== null
            && $account->is_active
            && ($payment->expires_at === null || $payment->expires_at->isFuture())
            && $account->productIdFor($payment->currency) !== null
            && $payment->consents()->exists();
    }

    private function unprocessable(): JsonResponse
    {
        return response()->json(['message' => 'unavailable'], 422);
    }

    private function createSession(Payment $payment): JsonResponse
    {
        $account = $payment->dodoAccount;
        $client = app()->make(DodoClient::class, ['apiKey' => $account->api_key, 'environment' => $account->environment]);

        try {
            $created = $client->createCheckoutSession(
                productId: $account->productIdFor($payment->currency),
                amountCents: (int) $payment->amount,
                currency: $payment->currency,
                email: (string) $payment->client_email,
                name: $payment->client_name,
                country: $payment->country,
                returnUrl: route('pay.show', $payment),
                metadata: [
                    'payhub_payment_uuid' => $payment->uuid,
                    'payhub_reference' => $payment->formattedReferenceCode(),
                ],
            );
        } catch (Throwable $e) {
            // Operators only: raw Dodo text goes to the log, never to the client (AC-9).
            Log::error('Dodo checkout session failed', [
                'payment_id' => $payment->uuid,
                'dodo_account_id' => $account->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'failed'], 502);
        }

        $payment->forceFill([
            'dodo_session_id' => $created['id'],
            'dodo_checkout_url' => $created['url'],
            'dodo_session_expires_at' => $created['expires_at'] ?? now()->addHours((int) config('services.dodo.session_ttl_hours', 24)),
        ])->save();

        return response()->json(['url' => $created['url']]);
    }
}
