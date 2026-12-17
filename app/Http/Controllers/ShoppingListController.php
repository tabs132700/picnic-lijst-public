<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreShoppingListRequest;
use App\Http\Requests\UpdateShoppingListRequest;
use App\Models\ShoppingList;
use App\Services\ListCart;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ShoppingListController extends Controller
{
    public function index(Settings $settings): JsonResponse
    {
        $lists = ShoppingList::with('items')->latest('updated_at')->latest('id')->get();

        return response()->json([
            'lists' => $lists->map(fn (ShoppingList $list) => [
                'id' => $list->id,
                'name' => $list->name,
                'is_standard' => $list->is_standard,
                'status' => $list->status,
                'item_count' => $list->itemCount(),
                'total_cents' => $list->totalCents(),
                'updated_at' => $list->updated_at?->toIso8601String(),
            ])->values(),
            'budget_cents' => self::budget($settings),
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

    /**
     * Copy a list with its items, to reuse it for a next order.
     */
    public function copy(ShoppingList $list): JsonResponse
    {
        $copy = DB::transaction(function () use ($list) {
            $copy = ShoppingList::create(['name' => Str::limit($list->name, 91, '').' (kopie)']);
            $list->items->each(fn ($item) => $copy->items()->create($item->only($item->getFillable())));

            return $copy;
        });

        return response()->json(['list' => $copy->fresh()->toApiArray()], 201);
    }

    public function setStatus(Request $request, ShoppingList $list): JsonResponse
    {
        $status = $request->validate(['status' => ['required', Rule::in([ShoppingList::OPEN, ShoppingList::DONE, ShoppingList::CANCELLED])]])['status'];

        if ($list->is_standard && $status !== ShoppingList::OPEN) {
            return response()->json(['message' => __('De standaardbestelling gebruik je steeds opnieuw. Maak er eerst een gewone lijst van.')], 422);
        }

        $list->forceFill(['status' => $status])->save();

        return response()->json(['list' => $list->toApiArray()]);
    }

    public function standard(Request $request, ShoppingList $list): JsonResponse
    {
        $list->markStandard((bool) $request->validate(['on' => ['required', 'boolean']])['on']);

        return response()->json(['list' => $list->toApiArray()]);
    }

    /** The most one order may cost, for everyone; null or 0 switches it off. */
    public function setBudget(Request $request, Settings $settings): JsonResponse
    {
        $data = $request->validate(
            ['budget_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000']],
            ['budget_cents.*' => __('Typ een bedrag, bijvoorbeeld 75.')],
        );
        $settings->set('budget_cents', (string) ($data['budget_cents'] ?? 0));

        return response()->json(['budget_cents' => self::budget($settings)]);
    }

    private static function budget(Settings $settings): ?int
    {
        return (int) $settings->get('budget_cents') ?: null;
    }

    public function destroy(ShoppingList $list, ListCart $cart): JsonResponse|Response
    {
        $amounts = $list->items->pluck('in_cart', 'picnic_product_id')->all();
        $list->delete();
        $taken = $cart->takeOut($amounts);

        return $taken === null ? response()->noContent() : response()->json(['cart' => [...$taken, 'kept' => false]]);
    }
}
