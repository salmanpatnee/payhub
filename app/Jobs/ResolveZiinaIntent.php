<?php

namespace App\Jobs;

use App\Models\ZiinaIntent;
use App\Services\Ziina\ZiinaChargeResolver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Runs one Ziina lookup, dispatched by the webhook (spec 0024, AC-7). The resolver alone decides the status. */
class ResolveZiinaIntent implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public readonly int $intentId) {}

    public function handle(ZiinaChargeResolver $resolver): void
    {
        $intent = ZiinaIntent::find($this->intentId);

        if ($intent !== null) {
            $resolver->resolve($intent, ZiinaChargeResolver::SOURCE_WEBHOOK);
        }
    }
}
