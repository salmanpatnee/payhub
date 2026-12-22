<?php

namespace App\Http\Controllers\Api\Central;

use App\Http\Controllers\Controller;
use App\Services\CentralBrands\SyncBrandsFromCentral;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Central's "brands changed" ping (spec 0022, AC-2). It carries no data: we answer at once, then pull the
 * list the same way the hourly job does. A lock keeps two pings from syncing at the same time.
 */
class CentralBrandsChangedController extends Controller
{
    public function __invoke(SyncBrandsFromCentral $sync): JsonResponse
    {
        if ($sync->isConfigured()) {
            dispatch(function () use ($sync) {
                Cache::lock('central:brands:sync', 120)->get(function () use ($sync) {
                    $result = $sync->run();

                    Log::info($result['line']);
                });
            })->afterResponse();
        }

        return response()->json(['accepted' => true], 202);
    }
}
