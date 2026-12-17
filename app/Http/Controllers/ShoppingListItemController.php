<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreShoppingListItemRequest;
use App\Http\Requests\UpdateShoppingListItemRequest;
use App\Models\ShoppingList;
use App\Models\ShoppingListItem;
use App\Services\Access;
use App\Services\ListCart;
use App\Services\Picnic\PicnicClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShoppingListItemController extends Controller
{
    public function store(StoreShoppingListItemRequest $request, ShoppingList $list, PicnicClient $picnic): JsonResponse
    {
        $data = $request->validated();
        $quantity = (int) ($data['quantity'] ?? 1);

        $created = $list->addProduct([
            'picnic_product_id' => $data['picnic_product_id'],
            'name' => $data['name'],
            'price_cents' => $data['price_cents'],
            'unit_quantity' => $data['unit_quantity'] ?? null,
            'added_by' => $data['added_by'] ?? null,
            'image_url' => isset($data['image_id']) ? $picnic->imageUrl($data['image_id']) : null,
        ], $quantity);

        return response()->json(['list' => $list->fresh()->toApiArray()], $created ? 201 : 200);
    }

    public function update(UpdateShoppingListItemRequest $request, ShoppingList $list, ShoppingListItem $item, ListCart $cart): JsonResponse
    {
        $item->update($request->validated());
        $taken = $this->takeOut($request, $cart, $item, max(0, $item->in_cart - $item->quantity));

        if ($taken !== null && ! $taken['failed'] && ! $taken['kept']) {
            ShoppingListItem::whereKey($item->id)->update(['in_cart' => $item->quantity]);
        }

        return response()->json(['list' => $list->fresh()->toApiArray(), 'cart' => $taken]);
    }

    public function destroy(Request $request, ShoppingList $list, ShoppingListItem $item, ListCart $cart): JsonResponse
    {
        $item->delete();
        $list->touch();
        $taken = $this->takeOut($request, $cart, $item, $item->in_cart);

        return response()->json(['list' => $list->fresh()->toApiArray(), 'cart' => $taken]);
    }

    /**
     * What leaves the list leaves the Picnic cart too, but only the admin may take things out of it.
     *
     * @return array{removed: int, failed: bool, kept: bool}|null
     */
    private function takeOut(Request $request, ListCart $cart, ShoppingListItem $item, int $count): ?array
    {
        if ($count === 0) {
            return null;
        }

        if ($request->attributes->get('role') !== Access::ADMIN) {
            return ['removed' => 0, 'failed' => false, 'kept' => true];
        }

        $taken = $cart->takeOut([$item->picnic_product_id => $count]);

        return $taken === null ? null : [...$taken, 'kept' => false];
    }
}
