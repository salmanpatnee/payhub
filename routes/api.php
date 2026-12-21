<?php

use App\Http\Controllers\Api\Central\CentralBrandListController;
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

        // Temporary brand export for Central's one time import (spec 0022, AC-14). Own counter, 6 a minute.
        // Remove after every deployment is imported.
        Route::get('brands', CentralBrandListController::class)
            ->middleware('central.token:6,brands')
            ->name('central.brands');

        // Personal data (spec 0021): own rate limit counter, and off until the switch is on.
        Route::middleware(['central.token:'.config('central.customers.rate_limit').',customers', 'central.customers'])
            ->group(function () {
                Route::get('customers', CentralCustomerListController::class)->name('central.customers.list');
                Route::get('customers/history', CentralCustomerHistoryController::class)->name('central.customers.history');
            });
    });
