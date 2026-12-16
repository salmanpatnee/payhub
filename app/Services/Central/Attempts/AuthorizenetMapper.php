<?php

namespace App\Services\Central\Attempts;

use App\Models\AuthorizenetChargeAttempt;
use App\Models\Payment;

class AuthorizenetMapper implements AttemptMapper
{
    use MapsAttempts;

    public function attempts(Payment $payment, int $cap): array
    {
        $query = AuthorizenetChargeAttempt::query()->where('payment_id', $payment->id);
        $total = (clone $query)->count();

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($cap)->get()
            ->map(function (AuthorizenetChargeAttempt $attempt): array {
                [$status, $reason] = match ($attempt->status) {
                    'approved' => [CentralAttemptLabels::SUCCEEDED, CentralAttemptLabels::PAID],
                    'declined' => [CentralAttemptLabels::FAILED, CentralAttemptLabels::DECLINED],
                    'check_details' => [CentralAttemptLabels::FAILED, CentralAttemptLabels::CHECK_DETAILS],
                    'error' => [CentralAttemptLabels::FAILED, CentralAttemptLabels::GATEWAY_ERROR],
                    'held' => [CentralAttemptLabels::PENDING, CentralAttemptLabels::HELD],
                    'sent' => [CentralAttemptLabels::PENDING, CentralAttemptLabels::STARTED],
                    default => [CentralAttemptLabels::UNCLEAR, CentralAttemptLabels::TIMED_OUT],
                };

                return $this->row($attempt->created_at, $status, $reason);
            })->all();

        return ['total' => $total, 'rows' => $rows];
    }
}
