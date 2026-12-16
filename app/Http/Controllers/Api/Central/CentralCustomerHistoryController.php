<?php

namespace App\Http\Controllers\Api\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\CentralCustomerHistoryRequest;
use App\Services\Central\CentralCustomerHistory;
use Illuminate\Http\JsonResponse;
use Throwable;

class CentralCustomerHistoryController extends Controller
{
    public function __invoke(CentralCustomerHistoryRequest $request, CentralCustomerHistory $history): JsonResponse
    {
        try {
            $body = $history->build($request->customerEmail());
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'customers_unavailable'], 503);
        }

        if ($body === null) {
            return response()->json(['error' => 'customer_not_found'], 404);
        }

        return response()->json($body);
    }
}
