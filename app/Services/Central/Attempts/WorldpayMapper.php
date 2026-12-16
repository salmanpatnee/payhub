<?php

namespace App\Services\Central\Attempts;

use App\Models\Payment;
use App\Models\WorldpayChargeAttempt;
use App\Models\WorldpayLookupAttempt;

/**
 * Worldpay keeps charge rows (own card fields, paused) and lookup rows (hosted page).
 * Both count; event rows (client returns) and repeat "pending" lookups do not.
 */
class WorldpayMapper implements AttemptMapper
{
    use MapsAttempts;

    private const LOOKUPS_COUNTED = ['paid', 'declined', 'closed', 'mismatch', 'error'];

    public function attempts(Payment $payment, int $cap): array
    {
        $charges = WorldpayChargeAttempt::query()
            ->where('payment_id', $payment->id)
            ->where('step', '<>', WorldpayChargeAttempt::STEP_EVENT);
        $lookups = WorldpayLookupAttempt::query()
            ->where('payment_id', $payment->id)
            ->whereIn('outcome', self::LOOKUPS_COUNTED);

        $total = (clone $charges)->count() + (clone $lookups)->count();

        $rows = [];
        foreach ($charges->orderByDesc('created_at')->orderByDesc('id')->limit($cap)->get() as $attempt) {
            [$status, $reason] = match ($attempt->outcome) {
                WorldpayChargeAttempt::OUTCOME_APPROVED => [CentralAttemptLabels::SUCCEEDED, CentralAttemptLabels::PAID],
                WorldpayChargeAttempt::OUTCOME_REFUSED => [CentralAttemptLabels::FAILED, CentralAttemptLabels::DECLINED],
                WorldpayChargeAttempt::OUTCOME_CHALLENGE_FAILED => [CentralAttemptLabels::FAILED, CentralAttemptLabels::THREE_DS_FAILED],
                WorldpayChargeAttempt::OUTCOME_ERROR => [CentralAttemptLabels::FAILED, CentralAttemptLabels::GATEWAY_ERROR],
                WorldpayChargeAttempt::OUTCOME_CHALLENGE_REQUIRED => [CentralAttemptLabels::PENDING, CentralAttemptLabels::THREE_DS_REQUIRED],
                WorldpayChargeAttempt::OUTCOME_ABANDONED => [CentralAttemptLabels::CANCELLED, CentralAttemptLabels::ABANDONED],
                default => [CentralAttemptLabels::UNCLEAR, CentralAttemptLabels::TIMED_OUT],
            };
            $rows[] = $this->row($attempt->created_at, $status, $reason);
        }

        foreach ($lookups->orderByDesc('created_at')->orderByDesc('id')->limit($cap)->get() as $attempt) {
            [$status, $reason] = match ($attempt->outcome) {
                'paid' => [CentralAttemptLabels::SUCCEEDED, CentralAttemptLabels::PAID],
                'declined' => [CentralAttemptLabels::FAILED, CentralAttemptLabels::DECLINED],
                'closed' => [CentralAttemptLabels::CANCELLED, CentralAttemptLabels::CLOSED],
                'mismatch' => [CentralAttemptLabels::UNCLEAR, CentralAttemptLabels::AMOUNT_MISMATCH],
                default => [CentralAttemptLabels::UNCLEAR, CentralAttemptLabels::STATUS_CHECK_FAILED],
            };
            $rows[] = $this->row($attempt->created_at, $status, $reason);
        }

        return ['total' => $total, 'rows' => $this->newestFirst($rows, $cap)];
    }
}
