<?php

namespace App\Services\Central\Attempts;

use App\Models\KurvLookupAttempt;
use App\Models\Payment;

/**
 * Kurv has no charge rows, only lookups. Lookups that just repeat "still pending",
 * "unknown" or "duplicate" are not attempts (spec 0021, AC-11).
 */
class KurvMapper implements AttemptMapper
{
    use MapsAttempts;

    private const COUNTED = ['paid', 'declined', 'closed', 'mismatch', 'error'];

    public function attempts(Payment $payment, int $cap): array
    {
        $query = KurvLookupAttempt::query()->where('payment_id', $payment->id)->whereIn('outcome', self::COUNTED);
        $total = (clone $query)->count();

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($cap)->get()
            ->map(function (KurvLookupAttempt $attempt): array {
                [$status, $reason] = match ($attempt->outcome) {
                    'paid' => [CentralAttemptLabels::SUCCEEDED, CentralAttemptLabels::PAID],
                    'declined' => [CentralAttemptLabels::FAILED, CentralAttemptLabels::DECLINED],
                    'closed' => [CentralAttemptLabels::CANCELLED, CentralAttemptLabels::CLOSED],
                    'mismatch' => [CentralAttemptLabels::UNCLEAR, CentralAttemptLabels::AMOUNT_MISMATCH],
                    default => [CentralAttemptLabels::UNCLEAR, CentralAttemptLabels::STATUS_CHECK_FAILED],
                };

                return $this->row($attempt->created_at, $status, $reason);
            })->all();

        return ['total' => $total, 'rows' => $rows];
    }
}
