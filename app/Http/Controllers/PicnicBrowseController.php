<?php

namespace App\Http\Controllers;

use App\Http\Requests\SearchProductsRequest;
use App\Services\Picnic\FoodSuggestions;
use App\Services\Picnic\PicnicAuthException;
use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\PicnicException;
use App\Services\Picnic\PicnicProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Categories, recipes and the live cart. Every page is fetched only when the
 * user opens it; nothing is loaded in advance.
 */
class PicnicBrowseController extends Controller
{
    private const DEFAULT_PORTIONS = 4;

    /** Our own category: Picnic spreads halal over several shelves. */
    private const HALAL = 'halal';

    public function categories(PicnicClient $picnic, ?string $category = null): JsonResponse
    {
        $categories = array_map($this->withImage(...), $picnic->categories($category));

        if ($category === null) {
            array_unshift($categories, ['id' => self::HALAL, 'name' => 'Halal', 'image_id' => null, 'image_src' => null, 'has_products' => true]);
        }

        return response()->json(['categories' => $categories]);
    }

    public function products(PicnicClient $picnic, string $category): JsonResponse
    {
        return response()->json(['products' => array_map(
            fn (PicnicProduct $product) => $this->withImage($product->toArray()),
            $category === self::HALAL ? $picnic->halalProducts() : $picnic->categoryProducts($category),
        )]);
    }

    public function deals(Request $request, PicnicClient $picnic): JsonResponse
    {
        $data = $request->validate(['category' => ['sometimes', 'string', 'regex:/^[0-9]{1,10}$/']]);

        return response()->json(['products' => array_map(
            fn (PicnicProduct $product) => $this->withImage($product->toArray()),
            $picnic->deals($data['category'] ?? null),
        )]);
    }

    public function barcode(PicnicClient $picnic, string $gtin): JsonResponse
    {
        $product = $picnic->productByBarcode($gtin);

        return $product === null
            ? response()->json(['message' => __('Picnic kent deze barcode niet. Zoek het product op naam.')], 404)
            : response()->json(['product' => $this->withImage($product->toArray())]);
    }

    public function delivery(PicnicClient $picnic): JsonResponse
    {
        return response()->json(['delivery' => $picnic->nextDelivery()]);
    }

    public function suggestion(Request $request, FoodSuggestions $food): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:product,recipe'],
            'turn' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);
        $suggestion = $food->pick($data['type'], now('Europe/Amsterdam')->toDateString(), (int) ($data['turn'] ?? 0));

        if ($suggestion !== null) {
            $item = $suggestion['item'];
            $suggestion['item'] = $suggestion['type'] === 'product'
                ? $this->withImage($item)
                : [...$item, 'image_src' => $this->recipeImage($item['image_id'])];
        }

        return response()->json(['suggestion' => $suggestion]);
    }

    public function recipes(PicnicClient $picnic): JsonResponse
    {
        return $this->recipeList($picnic->recipes());
    }

    public function searchRecipes(SearchProductsRequest $request, PicnicClient $picnic): JsonResponse
    {
        return $this->recipeList($picnic->recipes($request->validated('q')));
    }

    public function recipe(Request $request, PicnicClient $picnic, string $recipe): JsonResponse
    {
        $data = $request->validate(
            ['portions' => ['sometimes', 'integer', 'min:1', 'max:12']],
            ['portions.*' => 'Kies 1 tot 12 personen.'],
        );
        $portions = (int) ($data['portions'] ?? self::DEFAULT_PORTIONS);

        try {
            $result = $picnic->recipe($recipe, $portions);
        } catch (PicnicAuthException $e) {
            throw $e;
        } catch (PicnicException $e) {
            // Some recipes only exist for 4 or 8 people; Picnic answers with an error for the rest.
            if ($portions === self::DEFAULT_PORTIONS) {
                throw $e;
            }

            $result = $picnic->recipe($recipe, self::DEFAULT_PORTIONS);
        }

        if ($result === null) {
            return response()->json(['message' => __('Dit recept kan niet worden geopend.')], 404);
        }

        $result['image_src'] = $this->recipeImage($result['image_id'], 'large');
        $result['ingredients'] = array_map($this->withImage(...), $result['ingredients']);

        return response()->json(['recipe' => $result]);
    }

    /** What is in the cart or was ordered lately, to ask the admin before adding it again. */
    public function bought(PicnicClient $picnic): JsonResponse
    {
        try {
            $ordered = $picnic->recentOrders();
        } catch (PicnicException) {
            $ordered = []; // the cart alone is still worth knowing
        }

        return response()->json(['cart' => $picnic->cartEnabled() ? $picnic->cartQuantities() : [], 'ordered' => $ordered]);
    }

    public function cart(PicnicClient $picnic): JsonResponse
    {
        if (! $picnic->cartEnabled()) {
            return $this->cartDisabled();
        }

        return $this->cartResponse($picnic);
    }

    public function removeFromCart(Request $request, PicnicClient $picnic, string $product): JsonResponse
    {
        if (! $picnic->cartEnabled()) {
            return $this->cartDisabled();
        }

        $count = (int) $request->validate(['count' => ['required', 'integer', 'min:1', 'max:999']])['count'];

        // Shared with the list transfer, which compares the cart before and after.
        $lock = Cache::lock('picnic.cart', 60);

        if (! $lock->get()) {
            return response()->json(['message' => __('De winkelmand wordt al aangepast. Wacht even.')], 409);
        }

        try {
            $picnic->removeFromCart($product, $count);

            // Show what is really in the cart now, not what we expect.
            return $this->cartResponse($picnic);
        } finally {
            $lock->release();
        }
    }

    private function cartDisabled(): JsonResponse
    {
        return response()->json(['message' => __('De Picnic-winkelmand staat uit in de instellingen (PICNIC_CART_ENABLED).')], 403);
    }

    private function cartResponse(PicnicClient $picnic): JsonResponse
    {
        $cart = $picnic->cart();
        $cart['items'] = array_map($this->withImage(...), $cart['items']);

        return response()->json(['cart' => $cart]);
    }

    /** @param  list<array<string, mixed>>  $recipes */
    private function recipeList(array $recipes): JsonResponse
    {
        return response()->json(['recipes' => array_map(
            fn (array $recipe) => [...$recipe, 'image_src' => $this->recipeImage($recipe['image_id'])],
            $recipes,
        )]);
    }

    private function withImage(array $item): array
    {
        return [...$item, 'image_src' => $item['image_id'] ? route('picnic.image', $item['image_id']) : null];
    }

    private function recipeImage(?string $id, ?string $size = null): ?string
    {
        return $id ? route('picnic.recipe-image', array_filter(['imageId' => $id, 'size' => $size])) : null;
    }
}
