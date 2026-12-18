<?php

namespace App\Http\Controllers\Api\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\CentralSummaryRequest;
use App\Services\CentralSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Throwable;

class CentralSummaryController extends Controller
{
    public function __invoke(CentralSummaryRequest $request, CentralSummary $summary): JsonResponse
    {
        $range = $request->range();
        $key = 'central:summary:v1'.($range ? ':'.$request->query('from').':'.$request->query('to') : '');

        try {
            $body = Cache::remember(
                $key,
                max(0, (int) config('central.cache_seconds')),
                fn () => $summary->build($range),
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'summary_unavailable'], 503);
        }

        return response()->json($body);
    }
}
