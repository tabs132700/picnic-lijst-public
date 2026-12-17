<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreShoppingListItemRequest;
use App\Models\SavedProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

abstract class SavedProductController extends Controller
{
    /** @return class-string<SavedProduct> */
    abstract protected function model(): string;

    public function index(): JsonResponse
    {
        return response()->json(['products' => $this->model()::oldest('id')->get()->map->toApiArray()]);
    }

    public function store(StoreShoppingListItemRequest $request): JsonResponse
    {
        $data = $request->validated();

        $this->model()::updateOrCreate(
            ['picnic_product_id' => $data['picnic_product_id']],
            Arr::only($data, ['name', 'price_cents', 'unit_quantity', 'image_id']),
        );

        return $this->index();
    }

    public function destroy(string $product): JsonResponse
    {
        $this->model()::where('picnic_product_id', $product)->delete();

        return $this->index();
    }
}
