<?php

namespace App\Http\Controllers;

use App\Models\ShoppingList;
use App\Models\Wish;
use App\Services\Picnic\PicnicClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WishController extends Controller
{
    private const MAX_OPEN = 100;

    /** How long the one who asked can still see the answer. */
    private const KEEP_DAYS = 7;

    public function index(): JsonResponse
    {
        $wishes = Wish::where('status', Wish::OPEN)
            ->orWhere('updated_at', '>', now()->subDays(self::KEEP_DAYS))
            ->latest('id')->get();

        return response()->json([
            'wishes' => $wishes->sortBy(fn (Wish $wish) => $wish->status !== Wish::OPEN)->map->toApiArray()->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:255'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'requested_by' => ['nullable', 'string', 'max:40', 'not_regex:/,/'],
            'product' => ['nullable', 'array:id,name,price_cents,unit_quantity,image_id'],
            'product.id' => ['required_with:product', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'product.name' => ['required_with:product', 'string', 'max:255'],
            'product.price_cents' => ['required_with:product', 'integer', 'min:0', 'max:10000000'],
            'product.unit_quantity' => ['nullable', 'string', 'max:255'],
            'product.image_id' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{1,128}$/'],
        ], [
            'body.required' => __('Typ wat je nodig hebt.'),
            'body.*' => __('Een aanvraag mag maximaal 255 tekens lang zijn.'),
            'quantity.*' => __('Het aantal moet tussen 1 en 999 liggen.'),
            'requested_by.*' => __('Een naam mag maximaal 40 tekens lang zijn, zonder komma.'),
            'product.*' => __('Dit product kan niet worden aangevraagd.'),
        ]);

        if (Wish::where('status', Wish::OPEN)->count() >= self::MAX_OPEN) {
            return response()->json(['message' => __('Er staan al :max aanvragen open. Wacht tot de beheerder ze heeft bekeken.', ['max' => self::MAX_OPEN])], 422);
        }

        Wish::where('status', '!=', Wish::OPEN)->where('updated_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        Wish::create($data);

        return $this->index();
    }

    /** Only for the admin. An approved product goes straight on the given list. */
    public function update(Request $request, Wish $wish, PicnicClient $picnic): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([Wish::APPROVED, Wish::DECLINED])],
            'list_id' => [Rule::requiredIf($wish->product !== null && $request->input('status') === Wish::APPROVED), 'integer', 'exists:shopping_lists,id'],
        ], ['list_id.*' => __('Deze lijst bestaat niet meer. Open eerst een andere lijst.')]);

        $list = isset($data['list_id']) ? ShoppingList::find($data['list_id']) : null;

        DB::transaction(function () use ($wish, $data, $list, $picnic) {
            // Decided once: a second tap, or a tap on another device, adds nothing.
            $changed = Wish::whereKey($wish->id)->where('status', Wish::OPEN)->update(['status' => $data['status'], 'updated_at' => now()]);

            if ($changed === 0 || $data['status'] !== Wish::APPROVED || $wish->product === null || $list === null) {
                return;
            }

            $list->addProduct([
                'picnic_product_id' => $wish->product['id'],
                'name' => $wish->product['name'],
                'price_cents' => $wish->product['price_cents'],
                'unit_quantity' => $wish->product['unit_quantity'] ?? null,
                'image_url' => isset($wish->product['image_id']) ? $picnic->imageUrl($wish->product['image_id']) : null,
                'added_by' => $wish->requested_by,
            ], $wish->quantity);
        });

        return $this->index();
    }
}
