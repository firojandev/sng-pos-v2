<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\Api\V1\DashboardController;
use Modules\Core\Http\Controllers\Api\V1\LookupController;

Route::prefix('v1')->name('v1.')->middleware(['auth:api', 'api.shop'])->group(function () {
    Route::get('dashboard/sales', [DashboardController::class, 'sales'])->name('dashboard.sales');

    Route::prefix('lookups')->name('lookups.')->group(function () {
        Route::get('categories', [LookupController::class, 'categories'])->name('categories')->middleware('permission:products.view|products.create');
        Route::get('units', [LookupController::class, 'units'])->name('units')->middleware('permission:products.view|products.create');
        Route::get('warehouses', [LookupController::class, 'warehouses'])->name('warehouses')->middleware('permission:sales.create|purchase.create');
        Route::get('accounts', [LookupController::class, 'accounts'])->name('accounts')->middleware('permission:sales.create|purchase.create');
        Route::get('payment-methods', [LookupController::class, 'paymentMethods'])->name('payment-methods')->middleware('permission:sales.create|purchase.create');
        Route::get('customers', [LookupController::class, 'customers'])->name('customers')->middleware('permission:sales.create');
        Route::get('suppliers', [LookupController::class, 'suppliers'])->name('suppliers')->middleware('permission:purchase.create');
    });
});
