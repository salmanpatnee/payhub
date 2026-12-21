<?php

namespace App\Console\Commands;

use App\Services\CentralBrands\SyncBrandsFromCentral;
use Illuminate\Console\Command;

class SyncBrandsCommand extends Command
{
    protected $signature = 'central:sync-brands';

    protected $description = 'Copy the brand list from PayHub Central into this deployment (spec 0022)';

    public function handle(SyncBrandsFromCentral $sync): int
    {
        if (! $sync->isConfigured()) {
            $this->error('Brand sync: CENTRAL_BRANDS_URL and CENTRAL_BRANDS_TOKEN are not both set. Nothing changed.');

            return self::FAILURE;
        }

        $result = $sync->run();

        $result['ok'] ? $this->info($result['line']) : $this->error($result['line']);

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
