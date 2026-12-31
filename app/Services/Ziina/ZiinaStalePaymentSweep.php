<?php

namespace App\Services\Ziina;

use App\Models\ZiinaIntent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Scheduled backstop (spec 0024, AC-8): asks Ziina about every open link, every run for the first 72 hours and
 * once a day after that. Read only, and it works with QUEUE_CONNECTION=sync.
 */
class ZiinaStalePaymentSweep
{
    public function __invoke(): void
    {
        $resolver = app(ZiinaChargeResolver::class);
        $young = now()->subHours((int) config('services.ziina.sweep_hours', 72));

        ZiinaIntent::query()
            ->openForLookup()
            ->where(fn ($query) => $query
                ->where('created_at', '>=', $young)
                // Older links are asked once a day. A failed link that has expired is not asked any more.
                ->orWhere(fn ($old) => $old
                    ->where('last_status', '!=', ZiinaIntent::STATUS_EXPIRED_FAILED)
                    ->where(fn ($due) => $due->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subDay()))))
            ->lazyById()
            ->each(function (ZiinaIntent $intent) use ($resolver): void {
                try {
                    $resolver->resolve($intent, ZiinaChargeResolver::SOURCE_SWEEP);
                } catch (Throwable $e) {
                    // One bad link never stops the others.
                    Log::warning('Ziina sweep failed for a link', ['ziina_intent' => $intent->id, 'error' => $e->getMessage()]);
                }
            });
    }
}
