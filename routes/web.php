<?php

use App\Http\Controllers\PageController;
use App\Http\Controllers\PicnicImageController;
use App\Http\Controllers\PicnicSearchController;
use App\Http\Controllers\ShoppingListController;
use App\Http\Controllers\ShoppingListItemController;
use Illuminate\Support\Facades\Route;

Route::get('/', PageController::class)->name('home');

Route::get('/picnic/search', PicnicSearchController::class)
    ->middleware('throttle:30,1')
    ->name('picnic.search');

Route::get('/picnic/images/{imageId}', PicnicImageController::class)
    ->where('imageId', '[A-Za-z0-9]{1,128}')
    ->middleware('throttle:120,1')
    ->name('picnic.image');

Route::apiResource('lists', ShoppingListController::class)
    ->parameters(['lists' => 'list']);

Route::scopeBindings()->group(function () {
    Route::apiResource('lists.items', ShoppingListItemController::class)
        ->only(['store', 'update', 'destroy'])
        ->parameters(['lists' => 'list']);
});
