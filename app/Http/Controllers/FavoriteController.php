<?php

namespace App\Http\Controllers;

use App\Models\Favorite;
use App\Services\Picnic\PicnicClient;
use Illuminate\Http\JsonResponse;

class FavoriteController extends SavedProductController
{
    /** What a favourite costs today, and whether it is on offer. */
    public function price(Favorite $favorite, PicnicClient $picnic): JsonResponse
    {
        $product = $picnic->currentProduct($favorite->picnic_product_id, $favorite->name);

        return response()->json(['product' => $product === null ? null : [
            ...$product->toArray(),
            'image_src' => $product->imageId ? route('picnic.image', $product->imageId) : null,
        ]]);
    }

    protected function model(): string
    {
        return Favorite::class;
    }
}
