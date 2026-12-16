<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreShoppingListRequest;
use App\Http\Requests\UpdateShoppingListRequest;
use App\Models\ShoppingList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class ShoppingListController extends Controller
{
    public function index(): JsonResponse
    {
        $lists = ShoppingList::with('items')->latest('updated_at')->latest('id')->get();

        return response()->json([
            'lists' => $lists->map(fn (ShoppingList $list) => [
                'id' => $list->id,
                'name' => $list->name,
                'item_count' => $list->itemCount(),
                'total_cents' => $list->totalCents(),
                'updated_at' => $list->updated_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function store(StoreShoppingListRequest $request): JsonResponse
    {
        $list = ShoppingList::create($request->validated());

        return response()->json(['list' => $list->toApiArray()], 201);
    }

    public function show(ShoppingList $list): JsonResponse
    {
        return response()->json(['list' => $list->toApiArray()]);
    }

    public function update(UpdateShoppingListRequest $request, ShoppingList $list): JsonResponse
    {
        $list->update($request->validated());

        return response()->json(['list' => $list->toApiArray()]);
    }

    public function destroy(ShoppingList $list): Response
    {
        $list->delete();

        return response()->noContent();
    }
}
