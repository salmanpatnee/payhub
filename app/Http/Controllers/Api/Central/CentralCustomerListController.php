<?php

namespace App\Http\Controllers\Api\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\CentralCustomerListRequest;
use App\Services\Central\CentralCustomerList;
use Illuminate\Http\JsonResponse;
use Throwable;

class CentralCustomerListController extends Controller
{
    public function __invoke(CentralCustomerListRequest $request, CentralCustomerList $list): JsonResponse
    {
        try {
            $body = $list->build(
                $request->windowName(),
                $request->type(),
                $request->searchText(),
                $request->page(),
                $request->perPage(),
                $request->range(),
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'customers_unavailable'], 503);
        }

        return response()->json($body);
    }
}
