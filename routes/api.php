<?php

use App\Http\Controllers\Api\Central\CentralCustomerHistoryController;
use App\Http\Controllers\Api\Central\CentralCustomerListController;
use App\Http\Controllers\Api\Central\CentralSummaryController;
use Illuminate\Support\Facades\Route;

Route::prefix('central/v1')
    ->middleware(['central.enabled', 'throttle:central-ip'])
    ->group(function () {
        Route::get('summary', CentralSummaryController::class)
            ->middleware('central.token')
            ->name('central.summary');

        // Personal data (spec 0021): own rate limit counter, and off until the switch is on.
        Route::middleware(['central.token:'.config('central.customers.rate_limit').',customers', 'central.customers'])
            ->group(function () {
                Route::get('customers', CentralCustomerListController::class)->name('central.customers.list');
                Route::get('customers/history', CentralCustomerHistoryController::class)->name('central.customers.history');
            });
    });
