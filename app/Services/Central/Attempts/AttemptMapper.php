<?php

namespace App\Services\Central\Attempts;

use App\Models\Payment;

/**
 * Turns one payment's attempt rows into the three fields the central dashboard
 * sees: at, status, reason. One implementation per source table; the only code
 * that knows that source's field names (spec 0021).
 */
interface AttemptMapper
{
    /**
     * Newest first, at most $cap rows, with the real count before the cap.
     *
     * @return array{total: int, rows: list<array{at: string, status: string, reason: string}>}
     */
    public function attempts(Payment $payment, int $cap): array;
}
