<?php

namespace App\Console\Commands;

use App\Enums\PaymentProvider;
use App\Models\Payment;
use App\Services\Paddle\PaddleTransactionCanceller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Cancels the Paddle transaction of an expired, still pending Paddle payment (spec 0019, AC-8), so an expired
 * link cannot be paid at Paddle. Fails closed: a transaction Paddle will not cancel (paid, completed, or an error)
 * is left alone and tried again on the next run. It never changes Payment.status.
 */
class CancelExpiredPaddleTransactions extends Command
{
    protected $signature = 'paddle:cancel-expired-transactions {--limit=100}';

    protected $description = 'Cancel the Paddle transaction of expired pending Paddle payments';

    public function handle(PaddleTransactionCanceller $canceller): int
    {
        $payments = Payment::query()
            ->where('provider', PaymentProvider::Paddle->value)
            ->where('status', 'pending')
            ->whereNotNull('paddle_transaction_id')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            // A cancelled transaction is recorded in the cache so the same one is not sent to Paddle every run.
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        $cancelled = 0;

        foreach ($payments as $payment) {
            $key = 'paddle:expired-cancelled:'.$payment->id;

            if (Cache::has($key)) {
                continue;
            }

            $lock = Cache::lock('paddle:checkout:'.$payment->id, (int) config('services.paddle.lock_seconds', 45));

            if (! $lock->get()) {
                continue;
            }

            try {
                if ($canceller->cancel($payment) === PaddleTransactionCanceller::CANCELLED) {
                    Cache::put($key, 1, now()->addDays(7));
                    $cancelled++;
                }
            } finally {
                $lock->release();
            }
        }

        $this->info("Cancelled {$cancelled} expired Paddle transaction(s).");

        return self::SUCCESS;
    }
}
