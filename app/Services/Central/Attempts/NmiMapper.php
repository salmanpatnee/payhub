<?php

namespace App\Services\Central\Attempts;

use App\Models\NmiChargeAttempt;
use App\Models\Payment;

class NmiMapper implements AttemptMapper
{
    use MapsAttempts;

    public function attempts(Payment $payment, int $cap): array
    {
        $query = NmiChargeAttempt::query()->where('payment_id', $payment->id);
        $total = (clone $query)->count();

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($cap)->get()
            ->map(function (NmiChargeAttempt $attempt): array {
                [$status, $reason] = match ($attempt->status) {
                    'approved' => [CentralAttemptLabels::SUCCEEDED, CentralAttemptLabels::PAID],
                    'declined' => [CentralAttemptLabels::FAILED, CentralAttemptLabels::DECLINED],
                    'check_details' => [CentralAttemptLabels::FAILED, CentralAttemptLabels::CHECK_DETAILS],
                    '3ds_failed' => [CentralAttemptLabels::FAILED, CentralAttemptLabels::THREE_DS_FAILED],
                    'error' => [CentralAttemptLabels::FAILED, CentralAttemptLabels::GATEWAY_ERROR],
                    'sent' => [CentralAttemptLabels::PENDING, CentralAttemptLabels::STARTED],
                    default => [CentralAttemptLabels::UNCLEAR, CentralAttemptLabels::TIMED_OUT],
                };

                return $this->row($attempt->created_at, $status, $reason);
            })->all();

        return ['total' => $total, 'rows' => $rows];
    }
}
