<?php

use Illuminate\Support\Facades\Route;
use Modules\Purchase\Http\Controllers\Api\V1\PurchaseController;

Route::prefix('v1')->name('v1.')->middleware(['auth:api', 'api.shop', 'feature:purchase'])->group(function () {
    Route::get('purchases', [PurchaseController::class, 'index'])->name('purchases.index')->middleware('permission:purchase.view');
    Route::post('purchases', [PurchaseController::class, 'store'])->name('purchases.store')->middleware('permission:purchase.create');
    Route::get('purchases/{purchase}', [PurchaseController::class, 'show'])->whereNumber('purchase')->name('purchases.show')->middleware('permission:purchase.view');
});
