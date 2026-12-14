<?php

namespace App\Services\Paddle;

use App\Models\Payment;
use Illuminate\Support\Facades\Log;

/**
 * Cancels a payment's Paddle transaction before PayHub deletes or expires the payment (spec 0019, AC-8).
 * Fails closed: the payment may go ahead only when Paddle accepts the cancel (or there is nothing to cancel).
 * A paid or completed transaction is refused by Paddle, which blocks the delete.
 */
class PaddleTransactionCanceller
{
    public const CANCELLED = 'cancelled';

    /** Paddle refused because the transaction is already paid or completed. */
    public const CONFIRMING = 'confirming';

    /** The call failed or timed out, so nothing is known. */
    public const FAILED = 'failed';

    public function cancel(Payment $payment, ?PaddleSentry $sentry = null): string
    {
        if ($payment->paddle_transaction_id === null) {
            return self::CANCELLED;
        }

        $payment->loadMissing('paddleAccount');
        $account = $payment->paddleAccount;

        if ($account === null) {
            return self::FAILED;
        }

        $client = app()->make(PaddleClient::class, ['apiKey' => $account->api_key, 'environment' => $account->environment]);

        try {
            $client->cancelTransaction($payment->paddle_transaction_id);
        } catch (PaddleException $e) {
            // Already cancelled (the expiry sweep did it): the goal is met, so the delete may go ahead.
            if ($e->isAlreadyCancelled()) {
                return self::CANCELLED;
            }

            Log::warning('Paddle transaction cancel refused or failed', [
                'payment_id' => $payment->uuid,
                'paddle_account_id' => $account->id,
                'reason' => $e->reason,
                'error_code' => $e->errorCode,
            ]);

            if ($e->isNotCancellable()) {
                return self::CONFIRMING;
            }

            ($sentry ?? app(PaddleSentry::class))->capture('cancel_failed', [
                'paddle_account_id' => $account->id,
                'reason' => $e->reason,
                'error_code' => $e->errorCode,
            ], 'warning');

            return self::FAILED;
        }

        return self::CANCELLED;
    }
}
