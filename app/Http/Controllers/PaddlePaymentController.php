<?php

namespace App\Http\Controllers;

use App\Enums\PaymentProvider;
use App\Http\Requests\PaddlePageEventRequest;
use App\Models\Payment;
use App\Services\Paddle\PaddleClient;
use App\Services\Paddle\PaddleException;
use App\Services\Paddle\PaddleSentry;
use App\Support\ClientInfo;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Paddle inline checkout pay thread (spec 0019, AC-7, AC-10, AC-15).
 *
 * The server creates one Paddle transaction per payment from the amount on the Payment record. The browser
 * never sends an amount, currency, product or account, and nothing here marks a payment paid: only the signed
 * webhook does (HandlePaddleWebhookJob).
 */
class PaddlePaymentController extends Controller
{
    public function checkout(Payment $payment, PaddleSentry $sentry): JsonResponse
    {
        $payment->loadMissing('paddleAccount');

        if (! $this->payable($payment)) {
            return $this->unprocessable();
        }

        $lock = Cache::lock('paddle:checkout:'.$payment->id, (int) config('services.paddle.lock_seconds', 45));

        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'busy'], 409);
        }

        try {
            // A caller that waited for the lock reads the payment again first.
            $payment->refresh()->loadMissing('paddleAccount');

            if (! $this->payable($payment)) {
                return $this->unprocessable();
            }

            $account = $payment->paddleAccount;

            // One transaction per payment: reuse it on every later call.
            if ($payment->paddle_transaction_id === null) {
                $client = app()->make(PaddleClient::class, ['apiKey' => $account->api_key, 'environment' => $account->environment]);

                try {
                    $created = $client->createTransaction($payment, $account->product_id);
                } catch (PaddleException $e) {
                    // Operators only: Paddle's own code goes to the log, never to the client (AC-9).
                    Log::error('Paddle transaction create failed', [
                        'payment_id' => $payment->uuid,
                        'paddle_account_id' => $account->id,
                        'reason' => $e->reason,
                        'error_code' => $e->errorCode,
                    ]);
                    $sentry->capture('checkout_failed', [
                        'paddle_account_id' => $account->id,
                        'reason' => $e->reason,
                        'error_code' => $e->errorCode,
                    ]);

                    return response()->json(['message' => 'failed'], 502);
                }

                $payment->forceFill(['paddle_transaction_id' => $created['id']])->save();
            }

            return response()->json([
                'transactionId' => $payment->paddle_transaction_id,
                'clientToken' => $account->client_token,
                'environment' => $account->environment,
            ]);
        } finally {
            $lock->release();
        }
    }

    /** Polled by the waiting state. Reads Payment.status only, never calls Paddle. */
    public function status(Payment $payment): JsonResponse
    {
        abort_unless($payment->provider === PaymentProvider::Paddle, 404);

        return response()->json([
            'state' => $payment->trashed() ? 'unavailable' : match ($payment->status) {
                'completed' => 'completed',
                'pending' => 'waiting',
                default => 'unavailable',
            },
        ]);
    }

    /**
     * A diagnostic report from the pay page (AC-15). Writes one row and nothing else: no status, no lock,
     * no Paddle call. 204 on success, 422 for an event name outside the list (the form request).
     */
    public function event(PaddlePageEventRequest $request, Payment $payment): Response
    {
        abort_unless($payment->provider === PaymentProvider::Paddle, 404);

        $payment->paddlePageEvents()->create([
            'event' => (string) $request->validated('event'),
            'code' => $this->cleanText($request->validated('code'), 64),
            'detail' => $this->cleanText($request->validated('detail'), 255),
            'client_info' => ClientInfo::describe($request->userAgent()),
        ]);

        return response()->noContent();
    }

    /** Text from the browser is untrusted: no control characters, no long digit runs, short (AC-15). */
    private function cleanText(?string $text, int $max): ?string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $text);
        $text = (string) preg_replace('/\d{12,}/', '[number removed]', $text);
        $text = trim(Str::limit($text, $max, ''));

        return $text === '' ? null : $text;
    }

    private function payable(Payment $payment): bool
    {
        $account = $payment->paddleAccount;

        return $payment->provider === PaymentProvider::Paddle
            && ! $payment->trashed()
            && $payment->status === 'pending'
            && $account !== null
            && $account->is_active
            && ($payment->expires_at === null || $payment->expires_at->isFuture())
            && $payment->consents()->exists();
    }

    private function unprocessable(): JsonResponse
    {
        return response()->json(['message' => 'unavailable'], 422);
    }
}
