<?php

namespace App\Services\Central\Attempts;

use App\Models\MpgsChargeAttempt;
use App\Models\Payment;

class MpgsMapper implements AttemptMapper
{
    use MapsAttempts;

    public function attempts(Payment $payment, int $cap): array
    {
        $query = MpgsChargeAttempt::query()->where('payment_id', $payment->id);
        $total = (clone $query)->count();

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($cap)->get()
            ->map(function (MpgsChargeAttempt $attempt): array {
                $threeDsFailed = preg_match('/FAIL|REJECT|DENIED/i', (string) $attempt->auth_status) === 1;

                [$status, $reason] = match ($attempt->status) {
                    'approved' => [CentralAttemptLabels::SUCCEEDED, CentralAttemptLabels::PAID],
                    'declined' => [CentralAttemptLabels::FAILED, $threeDsFailed ? CentralAttemptLabels::THREE_DS_FAILED : CentralAttemptLabels::DECLINED],
                    'hard_error' => [CentralAttemptLabels::FAILED, $threeDsFailed ? CentralAttemptLabels::THREE_DS_FAILED : CentralAttemptLabels::GATEWAY_ERROR],
                    'abandoned' => [CentralAttemptLabels::CANCELLED, CentralAttemptLabels::ABANDONED],
                    'prepared', 'pending' => [CentralAttemptLabels::PENDING, CentralAttemptLabels::STARTED],
                    default => [CentralAttemptLabels::UNCLEAR, CentralAttemptLabels::TIMED_OUT],
                };

                return $this->row($attempt->created_at, $status, $reason);
            })->all();

        return ['total' => $total, 'rows' => $rows];
    }
}
