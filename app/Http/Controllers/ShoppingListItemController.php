<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreShoppingListItemRequest;
use App\Http\Requests\UpdateShoppingListItemRequest;
use App\Models\ShoppingList;
use App\Models\ShoppingListItem;
use App\Services\Picnic\PicnicClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ShoppingListItemController extends Controller
{
    private const MAX_QUANTITY = 99;

    /**
     * Add a product; if it is already on the list, increment its quantity
     * (the original price snapshot is kept).
     */
    public function store(StoreShoppingListItemRequest $request, ShoppingList $list, PicnicClient $picnic): JsonResponse
    {
        $data = $request->validated();
        $quantity = (int) ($data['quantity'] ?? 1);

        $created = DB::transaction(function () use ($list, $data, $quantity, $picnic) {
            $item = $list->items()->where('picnic_product_id', $data['picnic_product_id'])->lockForUpdate()->first();

            if ($item) {
                $item->update(['quantity' => min(self::MAX_QUANTITY, $item->quantity + $quantity)]);

                return false;
            }

            $list->items()->create([
                'picnic_product_id' => $data['picnic_product_id'],
                'name' => $data['name'],
                'price_cents' => $data['price_cents'],
                'unit_quantity' => $data['unit_quantity'] ?? null,
                'image_url' => isset($data['image_id']) ? $picnic->imageUrl($data['image_id']) : null,
                'quantity' => $quantity,
            ]);

            return true;
        });

        return response()->json(['list' => $list->fresh()->toApiArray()], $created ? 201 : 200);
    }

    public function update(UpdateShoppingListItemRequest $request, ShoppingList $list, ShoppingListItem $item): JsonResponse
    {
        $item->update($request->validated());

        return response()->json(['list' => $list->fresh()->toApiArray()]);
    }

    public function destroy(ShoppingList $list, ShoppingListItem $item): JsonResponse
    {
        $item->delete();
        $list->touch();

        return response()->json(['list' => $list->fresh()->toApiArray()]);
    }
}
