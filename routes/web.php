<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\LowProductController;
use App\Http\Controllers\NoteController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PicnicBrowseController;
use App\Http\Controllers\PicnicImageController;
use App\Http\Controllers\PicnicProductController;
use App\Http\Controllers\PicnicSearchController;
use App\Http\Controllers\PinController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\ShoppingListCartController;
use App\Http\Controllers\ShoppingListController;
use App\Http\Controllers\ShoppingListItemController;
use App\Http\Controllers\WishController;
use Illuminate\Support\Facades\Route;

Route::get('/', PageController::class)->name('home');

Route::get('/pin', [PinController::class, 'show'])->name('pin.show');
Route::post('/pin', [PinController::class, 'store'])->name('pin.store');
Route::delete('/pin', [PinController::class, 'destroy'])->name('pin.destroy');

// Only for the admin.
Route::middleware('admin')->group(function () {
    Route::get('/setup', [SetupController::class, 'show'])->name('setup.show');
    Route::post('/setup/done', [SetupController::class, 'done']);

    Route::get('/account', [AccountController::class, 'show'])->name('account.show');
    Route::get('/account/spending', [AccountController::class, 'spending']);
    Route::post('/account/pins', [AccountController::class, 'pins']);
    Route::post('/account/picnic', [AccountController::class, 'link'])->middleware('throttle:10,10,account-link');
    // Each code is a real text message or e-mail, and codes must not be guessable.
    Route::post('/account/picnic/code', [AccountController::class, 'sendCode'])->middleware('throttle:3,10,account-code');
    Route::post('/account/picnic/verify', [AccountController::class, 'verify'])->middleware('throttle:5,10,account-verify');
    Route::delete('/account/picnic', [AccountController::class, 'disconnect'])->middleware('throttle:5,10,account-disconnect');

    Route::put('/budget', [ShoppingListController::class, 'setBudget']);
    Route::put('/lists/{list}/standard', [ShoppingListController::class, 'standard']);
    Route::put('/lists/{list}/status', [ShoppingListController::class, 'setStatus']);
    Route::patch('/wishes/{wish}', [WishController::class, 'update'])->whereNumber('wish');

    Route::get('/account/keys', [ApiKeyController::class, 'index']);
    Route::post('/account/keys', [ApiKeyController::class, 'store']);
    Route::delete('/account/keys/{key}', [ApiKeyController::class, 'destroy'])->whereNumber('key');
});

// The third throttle argument gives each route its own counter; without it all
// throttled routes share one per visitor, and photos would use up the search limit.
Route::get('/picnic/search', PicnicSearchController::class)
    ->middleware('throttle:30,1,picnic-search')
    ->name('picnic.search');

Route::get('/picnic/products/{productId}', PicnicProductController::class)
    ->where('productId', 's?[0-9]{1,15}')
    ->middleware('throttle:60,1,picnic-product')
    ->name('picnic.product');

Route::post('/picnic/images', [PicnicImageController::class, 'prepare'])
    ->middleware('throttle:120,1,picnic-image-prepare')
    ->name('picnic.images.prepare');

Route::get('/picnic/images/{imageId}', PicnicImageController::class)
    ->where('imageId', '[A-Za-z0-9]{1,128}')
    ->middleware('throttle:600,1,picnic-image')
    ->name('picnic.image');

Route::get('/picnic/recipe-images/{imageId}', [PicnicImageController::class, 'recipe'])
    ->where('imageId', '[0-9a-f]{64}')
    ->middleware('throttle:600,1,picnic-image')
    ->name('picnic.recipe-image');

Route::controller(PicnicBrowseController::class)
    ->prefix('picnic')
    ->middleware('throttle:60,1,picnic-browse')
    ->where(['category' => '[A-Za-z0-9_& .-]{1,80}', 'recipe' => '[0-9a-f]{4,40}'])
    ->group(function () {
        Route::get('/categories', 'categories')->name('picnic.categories');
        Route::get('/categories/{category}', 'categories');
        Route::get('/categories/{category}/products', 'products');
        Route::get('/deals', 'deals')->name('picnic.deals');
        Route::get('/delivery', 'delivery')->name('picnic.delivery');
        Route::get('/suggestion', 'suggestion')->name('picnic.suggestion');
        Route::get('/recipes', 'recipes')->name('picnic.recipes');
        Route::get('/recipes/search', 'searchRecipes');
        Route::get('/recipes/{recipe}', 'recipe');
        Route::get('/cart', 'cart')->name('picnic.cart');
        Route::get('/bought', 'bought')->middleware('admin');
    });

Route::get('/notes', [NoteController::class, 'index'])->name('notes.index');
Route::post('/notes', [NoteController::class, 'store'])->name('notes.store');
Route::delete('/notes/{note}', [NoteController::class, 'destroy'])->whereNumber('note')->name('notes.destroy');

Route::get('/wishes', [WishController::class, 'index'])->name('wishes.index');
Route::post('/wishes', [WishController::class, 'store']);

Route::get('/low-products', [LowProductController::class, 'index'])->name('low.index');
Route::post('/low-products', [LowProductController::class, 'store'])->name('low.store');
Route::delete('/low-products/{product}', [LowProductController::class, 'destroy'])->name('low.destroy');

Route::get('/favorites', [FavoriteController::class, 'index'])->name('favorites.index');
Route::post('/favorites', [FavoriteController::class, 'store'])->name('favorites.store');
Route::delete('/favorites/{product}', [FavoriteController::class, 'destroy'])->name('favorites.destroy');

Route::get('/favorites/{favorite:picnic_product_id}/price', [FavoriteController::class, 'price'])
    ->middleware('throttle:60,1,favorite-price');

Route::get('/picnic/barcode/{gtin}', [PicnicBrowseController::class, 'barcode'])
    ->where('gtin', '[0-9]{8,14}')
    ->middleware('throttle:20,1,picnic-barcode');

Route::post('/lists/{list}/copy', [ShoppingListController::class, 'copy'])->name('lists.copy');

Route::delete('/picnic/cart/items/{product}', [PicnicBrowseController::class, 'removeFromCart'])
    ->where('product', '[A-Za-z0-9]{1,64}')
    ->middleware(['admin', 'throttle:60,1,picnic-cart-remove'])
    ->name('picnic.cart.remove');

Route::post('/lists/{list}/cart', ShoppingListCartController::class)
    ->middleware('throttle:6,1,picnic-cart')
    ->name('lists.cart');

Route::apiResource('lists', ShoppingListController::class)
    ->middlewareFor('destroy', 'admin')
    ->parameters(['lists' => 'list']);

Route::scopeBindings()->group(function () {
    Route::apiResource('lists.items', ShoppingListItemController::class)
        ->only(['store', 'update', 'destroy'])
        ->parameters(['lists' => 'list']);
});
