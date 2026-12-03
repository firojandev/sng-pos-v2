<?php

use Illuminate\Support\Facades\Route;
use Modules\Sales\Http\Controllers\Api\V1\SaleController;

Route::prefix('v1')->name('v1.')->middleware(['auth:api', 'api.shop', 'feature:sales'])->group(function () {
    Route::get('sales', [SaleController::class, 'index'])->name('sales.index')->middleware('permission:sales.view');
    Route::post('sales', [SaleController::class, 'store'])->name('sales.store')->middleware('permission:sales.create');
    Route::get('sales/{sale}', [SaleController::class, 'show'])->whereNumber('sale')->name('sales.show')->middleware('permission:sales.view');
});
