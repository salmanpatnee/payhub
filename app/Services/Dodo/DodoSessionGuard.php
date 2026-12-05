<?php

namespace App\Services\Dodo;

use App\Models\Payment;
use Throwable;

/**
 * Answers one question for a Dodo payment: is its checkout session still usable, or is a payment
 * possibly in flight on it? Used by the checkout endpoint (AC-7) and by cancel and delete (AC-8).
 * The only Dodo call here is the read only session lookup, which never writes status.
 */
class DodoSessionGuard
{
    public const NONE = 'none';

    public const LIVE = 'live';

    public const IN_FLIGHT = 'in_flight';

    public const FREE = 'free';

    public const UNKNOWN = 'unknown';

    /** Payment statuses that mean no money moved on that session, so a new one may replace it. */
    private const FREE_STATUSES = ['failed', 'cancelled', 'requires_payment_method'];

    private const IN_FLIGHT_STATUSES = ['succeeded', 'processing'];

    /** Live until the saved expiry plus the grace period, which covers clock differences. */
    public function isLive(Payment $payment): bool
    {
        if ($payment->dodo_session_id === null || $payment->dodo_session_expires_at === null) {
            return false;
        }

        return $payment->dodo_session_expires_at
            ->copy()
            ->addSeconds((int) config('services.dodo.session_grace_seconds', 600))
            ->isFuture();
    }

    /**
     * What to do with a session that is still inside its expiry. Dodo shows "Payment Failed" on a session
     * where a payment already failed and never lets the customer pay on it again, so that session must be
     * replaced. A session with a payment in flight must wait. A failed read keeps the link (the safe side:
     * no second session while a payment might be under way).
     *
     * @return 'reuse'|'waiting'|'replace'
     */
    public function liveSessionOutcome(Payment $payment): string
    {
        $account = $payment->dodoAccount;

        if ($account === null) {
            return 'reuse';
        }

        try {
            $client = app()->make(DodoClient::class, ['apiKey' => $account->api_key, 'environment' => $account->environment]);
            $reply = $client->sessionStatus($payment->dodo_session_id);
        } catch (Throwable) {
            return 'reuse';
        }

        return match (true) {
            in_array($reply['payment_status'], self::IN_FLIGHT_STATUSES, true) => 'waiting',
            $reply['payment_status'] !== null && $reply['payment_id'] !== null && in_array($reply['payment_status'], self::FREE_STATUSES, true) => 'replace',
            default => 'reuse',
        };
    }

    /** @return self::NONE|self::LIVE|self::IN_FLIGHT|self::FREE|self::UNKNOWN */
    public function check(Payment $payment): string
    {
        if ($payment->dodo_session_id === null) {
            return self::NONE;
        }

        if ($this->isLive($payment)) {
            return self::LIVE;
        }

        $account = $payment->dodoAccount;

        if ($account === null) {
            return self::UNKNOWN;
        }

        try {
            $client = app()->make(DodoClient::class, ['apiKey' => $account->api_key, 'environment' => $account->environment]);
            $status = $client->sessionStatus($payment->dodo_session_id)['payment_status'];
        } catch (Throwable) {
            // Fail closed: a failed read means no replacement, no cancel and no delete.
            return self::UNKNOWN;
        }

        return match (true) {
            $status === null || in_array($status, self::FREE_STATUSES, true) => self::FREE,
            in_array($status, self::IN_FLIGHT_STATUSES, true) => self::IN_FLIGHT,
            default => self::UNKNOWN,
        };
    }
}
