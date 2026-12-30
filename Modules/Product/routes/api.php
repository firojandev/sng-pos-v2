<?php

use Illuminate\Support\Facades\Route;
use Modules\Product\Http\Controllers\Api\V1\ProductController;
use Modules\Product\Http\Middleware\EnsureShopCatalogue;

Route::prefix('v1')->name('v1.')->middleware(['auth:api', 'api.shop', 'feature:products', EnsureShopCatalogue::class])->group(function () {
    Route::get('products', [ProductController::class, 'index'])->name('products.index')->middleware('permission:products.view');
    Route::post('products', [ProductController::class, 'store'])->name('products.store')->middleware('permission:products.create');
    Route::post('products/quick', [ProductController::class, 'quickStore'])->name('products.quick-store')->middleware('permission:products.create');
    Route::get('products/by-barcode', [ProductController::class, 'byBarcode'])->name('products.by-barcode')->middleware('permission:products.view|products.create');
    Route::get('products/{product}', [ProductController::class, 'show'])->whereNumber('product')->name('products.show')->middleware('permission:products.view');
});
