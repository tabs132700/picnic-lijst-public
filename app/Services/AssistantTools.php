<?php

namespace App\Services;

use App\Models\Favorite;
use App\Models\ShoppingList;
use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\PicnicProduct;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * What an AI assistant or another app with a key can do. Placing an order is
 * not possible: that only happens in the Picnic app.
 */
class AssistantTools
{
    private const MAX_RESULTS = 30;

    public function __construct(private readonly PicnicClient $picnic) {}

    /** @return array<string, array{description: string, read_only: bool, properties: array<string, array<string, mixed>>, required: list<string>, rules: array<string, list<string>>}> */
    private function definitions(): array
    {
        $query = ['query' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 100]];
        $queryRule = ['query' => ['required', 'string', 'min:2', 'max:100']];
        $product = ['product_id' => ['type' => 'string', 'description' => 'Product id from search_products, such as s1000549.']];
        $productRule = ['product_id' => ['required', 'string', 'regex:/^s?[0-9]{1,15}$/']];
        $count = ['count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 999, 'description' => 'How many. Default 1.']];
        $countRule = ['count' => ['sometimes', 'integer', 'min:1', 'max:999']];

        $tools = [
            'search_products' => $this->tool('Search Picnic products by name. Dutch words work best. Prices are in euro cents.', true, $query, ['query'], $queryRule),
            'get_deals' => $this->tool("Products on offer now, picked by Picnic's home page.", true),
            'search_recipes' => $this->tool('Search Picnic recipes, for example "airfryer" or "pasta".', true, $query, ['query'], $queryRule),
            'get_recipe' => $this->tool(
                'Ingredients (as Picnic products) and steps of one recipe, for 4 people.', true,
                ['recipe_id' => ['type' => 'string', 'description' => 'Recipe id from search_recipes.']], ['recipe_id'],
                ['recipe_id' => ['required', 'string', 'regex:/^[0-9a-f]{4,40}$/']],
            ),
            'get_lists' => $this->tool('All order lists in the app, with their products.', true),
            'get_favorites' => $this->tool('The favourite products saved in the app.', true),
            'create_list' => $this->tool(
                'Make a new, empty order list.', false,
                ['name' => ['type' => 'string', 'maxLength' => 100]], ['name'],
                ['name' => ['required', 'string', 'max:100']],
            ),
            'add_to_list' => $this->tool(
                'Add a product to an order list. Calling it twice adds it twice.', false,
                ['list_id' => ['type' => 'integer', 'description' => 'List id from get_lists.'], ...$product, ...$count], ['list_id', 'product_id'],
                ['list_id' => ['required', 'integer'], ...$productRule, ...$countRule],
            ),
        ];

        if ($this->picnic->cartEnabled()) {
            $tools['get_cart'] = $this->tool('The current Picnic cart: products, total and chosen delivery slot.', true);
            $tools['add_to_cart'] = $this->tool(
                'Put a product in the real Picnic cart. Calling it twice adds it twice. It does not place an order.', false,
                [...$product, ...$count], ['product_id'], [...$productRule, ...$countRule],
            );
        }

        return $tools;
    }

    private function tool(string $description, bool $readOnly, array $properties = [], array $required = [], array $rules = []): array
    {
        return ['description' => $description, 'read_only' => $readOnly, 'properties' => $properties, 'required' => $required, 'rules' => $rules];
    }

    /** @return list<array<string, mixed>> as the Model Context Protocol describes tools */
    public function list(): array
    {
        $tools = [];

        foreach ($this->definitions() as $name => $tool) {
            $tools[] = [
                'name' => $name,
                'description' => $tool['description'],
                'inputSchema' => ['type' => 'object', 'properties' => (object) $tool['properties'], 'required' => $tool['required']],
                'annotations' => ['readOnlyHint' => $tool['read_only'], 'destructiveHint' => false],
            ];
        }

        return $tools;
    }

    public function has(string $name): bool
    {
        return isset($this->definitions()[$name]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function call(string $name, array $input): array
    {
        $in = Validator::make($input, $this->definitions()[$name]['rules'])->validate();

        return match ($name) {
            'search_products' => ['products' => $this->products($this->picnic->search($in['query']))],
            'get_deals' => ['products' => $this->products($this->picnic->deals())],
            'search_recipes' => ['recipes' => array_map(fn (array $r) => collect($r)->only(['id', 'name', 'time'])->all(), $this->picnic->recipes($in['query']))],
            'get_recipe' => ['recipe' => $this->picnic->recipe($in['recipe_id'], 4) ?? $this->fail('recipe_id', 'Picnic has no recipe with this id.')],
            'get_lists' => ['lists' => ShoppingList::with('items')->latest('updated_at')->get()->map(fn (ShoppingList $list) => $this->describeList($list))->all()],
            'get_favorites' => ['products' => Favorite::oldest('id')->get()->map(fn (Favorite $f) => collect($f->toApiArray())->except(['image_id', 'image_src'])->all())->all()],
            'create_list' => ['list' => $this->describeList(ShoppingList::create(['name' => $in['name']]))],
            'add_to_list' => ['list' => $this->addToList((int) $in['list_id'], $in['product_id'], (int) ($in['count'] ?? 1))],
            'get_cart' => ['cart' => $this->picnic->cart()],
            'add_to_cart' => ['cart' => $this->addToCart($in['product_id'], (int) ($in['count'] ?? 1))],
        };
    }

    /** @param  list<PicnicProduct>  $products */
    private function products(array $products): array
    {
        return array_map(
            fn (PicnicProduct $p) => collect($p->toArray())->except(['image_id', 'image_url'])->all(),
            array_slice($products, 0, self::MAX_RESULTS),
        );
    }

    private function describeList(ShoppingList $list): array
    {
        return [
            'id' => $list->id,
            'name' => $list->name,
            'status' => $list->status,
            'total_cents' => $list->totalCents(),
            'items' => $list->items->map(fn ($item) => [
                'product_id' => $item->picnic_product_id,
                'name' => $item->name,
                'count' => $item->quantity,
                'price_cents' => $item->price_cents,
            ])->all(),
        ];
    }

    private function addToList(int $listId, string $productId, int $count): array
    {
        $list = ShoppingList::find($listId) ?? $this->fail('list_id', 'There is no list with this id.');
        $product = $this->picnic->product($productId) ?? $this->fail('product_id', 'Picnic has no product with this id.');

        $list->addProduct([
            'picnic_product_id' => $product->id,
            'name' => $product->name,
            'price_cents' => $product->priceCents,
            'unit_quantity' => $product->unitQuantity,
            'image_url' => $product->imageUrl,
        ], $count);

        return $this->describeList($list->fresh());
    }

    private function addToCart(string $productId, int $count): array
    {
        return Cache::lock('picnic.cart', 60)->block(10, function () use ($productId, $count) {
            $this->picnic->addToCart($productId, $count);

            return $this->picnic->cart();
        });
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
