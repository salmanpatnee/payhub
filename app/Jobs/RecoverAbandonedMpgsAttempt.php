<?php

namespace App\Jobs;

use App\Models\MpgsChargeAttempt;
use App\Services\Mpgs\MpgsChargeResolver;
use App\Services\Mpgs\MpgsOrderLookup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Second look at an attempt that ResolveMpgsChargeAttempt gave up on
 * (decline_reason = ABANDONED_REASON). On a sync queue that job runs once with
 * no retries, so a charge the gateway had not finished reporting was written
 * off for good. Read only: it only ever acts on an approved result, through the
 * shared MpgsChargeResolver, and never sends a charge.
 */
class RecoverAbandonedMpgsAttempt implements ShouldQueue
{
    use Queueable;

    public const ABANDONED_REASON = 'could not confirm with the gateway';

    public function __construct(
        public readonly int $attemptId,
    ) {}

    public function handle(MpgsOrderLookup $lookup, MpgsChargeResolver $resolver): void
    {
        $attempt = MpgsChargeAttempt::with('payment.mpgsAccount')->find($this->attemptId);

        if (! $attempt || $attempt->status !== 'abandoned' || $attempt->decline_reason !== self::ABANDONED_REASON) {
            return;
        }

        $attempt->update(['last_checked_at' => now()]);

        $found = $lookup->check($attempt);

        if ($found !== null && $found['classification'] === 'approved') {
            $resolver->resolve($attempt, 'approved', $found['entry']);
        }
    }
}
