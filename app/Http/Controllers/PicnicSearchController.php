<?php

namespace App\Http\Controllers;

use App\Http\Requests\SearchProductsRequest;
use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\PicnicProduct;
use Illuminate\Http\JsonResponse;

class PicnicSearchController extends Controller
{
    public function __invoke(SearchProductsRequest $request, PicnicClient $picnic): JsonResponse
    {
        $products = $picnic->search($request->validated('q'));

        return response()->json([
            'query' => $request->validated('q'),
            'products' => array_map(fn (PicnicProduct $p) => [
                ...$p->toArray(),
                // Images are served through our own proxy: the browser never calls Picnic.
                'image_src' => $p->imageId ? route('picnic.image', $p->imageId) : null,
            ], $products),
        ]);
    }
}
