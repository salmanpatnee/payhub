<?php

namespace App\Console\Commands;

use App\Services\Portal\PortalCompletedDelivery;
use Illuminate\Console\Command;

/**
 * Sends the "payment completed" message to the sales portal (spec 0020). Never changes Payment.status.
 */
class DeliverCompletedToPortal extends Command
{
    protected $signature = 'portal:deliver-completed';

    protected $description = 'Send completed payments to the sales portal, with retries';

    public function handle(PortalCompletedDelivery $delivery): int
    {
        $summary = $delivery->run();

        if ($summary['skipped'] !== null) {
            $this->line('Skipped: '.$summary['skipped']);

            return self::SUCCESS;
        }

        $this->line("Delivered {$summary['delivered']}, to retry {$summary['retry']}, given up {$summary['gave_up']}.");

        return self::SUCCESS;
    }
}
