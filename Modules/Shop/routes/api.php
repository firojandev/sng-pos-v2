<?php

use Illuminate\Support\Facades\Route;
use Modules\Shop\Http\Controllers\Api\V1\ShopSelectionController;

Route::prefix('v1')->name('v1.')->middleware('auth:api')->group(function () {
    Route::post('shops/{shop}/select', [ShopSelectionController::class, 'select'])->whereNumber('shop')->name('shops.select');
});
