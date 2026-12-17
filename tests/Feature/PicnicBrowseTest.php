<?php

namespace Tests\Feature;

use App\Services\Picnic\PicnicClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PicnicBrowseTest extends TestCase
{
    private string $hash;

    protected function setUp(): void
    {
        parent::setUp();

        config(['picnic.username' => 'test@example.com', 'picnic.password' => 'secret', 'picnic.cart_enabled' => true]);
        Http::preventStrayRequests();
        $this->hash = str_repeat('ab', 32);
    }

    private function fake(string $path, array $response): void
    {
        Http::fake([
            '*/user/login' => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
            "*{$path}*" => Http::response($response),
        ]);
    }

    private function text(string $markdown, array $extra = []): array
    {
        return ['type' => 'RICH_TEXT', 'markdown' => $markdown, ...$extra];
    }

    private function link(string $target, array $children): array
    {
        return ['type' => 'TOUCHABLE', 'onPress' => ['actionType' => 'OPEN', 'target' => "app.picnic://store/{$target}"], 'child' => ['children' => $children]];
    }

    public function test_categories_and_subcategories(): void
    {
        $image = ['type' => 'IMAGE', 'source' => ['id' => $this->hash]];
        $this->fake('/pages/', ['children' => [
            $this->link('page;id=L1-category-page-root,category_id=Koffie%26thee', [$image, $this->text('Koffie & thee')]),
            $this->link('page;id=L1-category-page-root,category_id=21724', [$image, $this->text('Fruit')]),
            $this->link('page;id=L2-category-page-root,category_id=21746', [$this->text('Citrus')]),
        ]]);

        $this->getJson('/picnic/categories')->assertOk()
            ->assertJsonPath('categories.0.id', 'halal')
            ->assertJsonPath('categories.1.id', 'Koffie&thee')
            ->assertJsonPath('categories.2.name', 'Fruit')
            ->assertJsonPath('categories.2.image_src', route('picnic.image', $this->hash))
            ->assertJsonCount(3, 'categories');

        $this->getJson('/picnic/categories/21724')->assertOk()
            ->assertExactJson(['categories' => [['id' => '21746', 'name' => 'Citrus', 'image_id' => null, 'image_src' => null]]]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'L1-category-page-root?category_id=21724'));
    }

    public function test_products_in_a_category(): void
    {
        $this->fake('/pages/L2-category-page-root', ['sellingUnit' => ['id' => 's1', 'name' => 'Mango', 'display_price' => 199]]);

        $this->getJson('/picnic/categories/21746/products')->assertOk()->assertJsonPath('products.0.name', 'Mango');
    }

    public function test_halal_category_only_has_products_named_halal(): void
    {
        $unit = fn (string $id, string $name) => ['sellingUnit' => ['id' => $id, 'name' => $name, 'display_price' => 199]];
        $this->fake('/pages/search-page-results', [$unit('s1', 'Wahid kipfilet halal'), $unit('s2', 'Ayran yoghurtdrink'), $unit('s3', 'Worst niet halal')]);

        $this->getJson('/picnic/categories/halal/products')->assertOk()
            ->assertJsonCount(1, 'products')->assertJsonPath('products.0.id', 's1');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'search_term=halal'));
    }

    public function test_recipe_list_and_search_tiles(): void
    {
        $photo = ['source' => ['id' => "recipes/{$this->hash}"]];
        $this->fake('/pages/', ['children' => [
            ['id' => 'core-recipe-tile-6ae05ff0', 'children' => [
                $this->text('#(#4B8505)Nieuw#(#4B8505)'), $photo,
                $this->text('Snel klaar!', ['textType' => 'SUBTITLE2']), $this->text('Quesedilla', ['textType' => 'SUBTITLE1']), $this->text('15 min', ['textType' => 'BODY2']),
            ]],
            ['id' => 'core-wide-recipe-tile__1', 'children' => [
                $this->link('page;id=x,selling_group_id=6bbb', [$this->text('Pasta vongole'), $this->text('#(#333333)20 minuten#(#333333)')]),
            ]],
        ]]);

        $this->getJson('/picnic/recipes')->assertOk()->assertJson(['recipes' => [
            ['id' => '6ae05ff0', 'name' => 'Quesedilla', 'tagline' => 'Snel klaar!', 'time' => '15 min', 'image_src' => route('picnic.recipe-image', $this->hash)],
            ['id' => '6bbb', 'name' => 'Pasta vongole', 'tagline' => null, 'time' => '20 min', 'image_src' => null],
        ]]);

        $this->getJson('/picnic/recipes/search?q=pasta')->assertOk();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'search_term=pasta') && str_contains($r->url(), 'is_recipe=true'));
        $this->getJson('/picnic/recipes/search?q=p')->assertStatus(422);
    }

    public function test_recipe_links_ingredients_to_products(): void
    {
        $tile = fn (string $id, array $texts) => ['id' => "core-wide-selling-unit-tile-{$id}", 'children' => [['source' => ['id' => 'picnic-page/icon']], ['source' => ['id' => $this->hash]], ...$texts]];
        $unit = fn (string $id, int $price, int $amount) => [$id => ['sellingUnitId' => $id, 'price' => $price, 'requiredAmount' => $amount]];

        $this->fake('/pages/selling-group-details-page', ['children' => [
            ['id' => 'sellablePageState', 'state' => ['portions' => 6]],
            ['id' => 'sellableContentState', 'state' => ['ingredientsState' => [
                ['ingredientId' => 'a', 'ingredientType' => 'CORE', 'isAvailable' => true, 'sellingUnits' => $unit('s1', 399, 3)],
                ['ingredientId' => 'b', 'ingredientType' => 'CUPBOARD', 'isAvailable' => true, 'sellingUnits' => $unit('s2', 1059, 1)],
            ]]],
            ['id' => 'selling-group-details-heading', 'children' => [$this->text('Favoriet', ['textAttributes' => ['size' => 14]]), $this->text('Quesedilla', ['textAttributes' => ['size' => 24]]), $this->text('Lekker.')]],
            ['id' => 'selling-group-time-and-price-section', 'children' => [$this->text('15 min'), $this->text('Totaal')]],
            $tile('a', [$this->text('2'), $this->text('#(#333333)Kipreepjes #(#333333)', ['textType' => 'SUBTITLE1']), $this->text('>'), $this->text("#(#333333)'t Slagershuys #(#333333)"), $this->text('3.99'), $this->text('150 gram'), $this->text('(450 g nodig)')]),
            $tile('b', [$this->text('Olijfolie', ['textType' => 'SUBTITLE1']), $this->text('10.59'), $this->text('750 ml')]),
            ['id' => 'instructions-section', 'children' => [$this->text('Stap 1'), $this->text('Snijd de **kip**.')]],
        ]]);

        $recipe = $this->getJson('/picnic/recipes/6ae05ff0?portions=6')->assertOk()->json('recipe');

        $this->assertSame(['Quesedilla', 'Lekker.', '15 min', 6, ['Snijd de kip.']], [$recipe['name'], $recipe['description'], $recipe['time'], $recipe['portions'], $recipe['steps']]);
        $this->assertSame(
            ['s1', "'t Slagershuys Kipreepjes", '150 gram', '450 g', 399, 3, false, $this->hash],
            array_map(fn ($key) => $recipe['ingredients'][0][$key], ['id', 'name', 'unit_quantity', 'needed', 'price_cents', 'quantity', 'cupboard', 'image_id']),
        );
        $this->assertTrue($recipe['ingredients'][1]['cupboard']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'portions=6'));
        $this->getJson('/picnic/recipes/6ae05ff0?portions=50')->assertStatus(422);
    }

    public function test_recipe_falls_back_to_four_people(): void
    {
        Http::fake([
            '*/user/login' => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
            '*portions=2*' => Http::response(['error' => 'x'], 500),
            '*portions=4*' => Http::response(['children' => [
                ['id' => 'sellablePageState', 'state' => ['portions' => 4]],
                ['id' => 'selling-group-details-heading', 'children' => [$this->text('Traybake')]],
            ]]),
        ]);

        $this->getJson('/picnic/recipes/6ae05ff0?portions=2')->assertOk()->assertJsonPath('recipe.portions', 4);
    }

    public function test_cart_is_shown_but_never_changed(): void
    {
        $this->fake('/cart', [
            'total_price' => 1134,
            'selected_slot' => ['slot_id' => 'b'],
            'delivery_slots' => [
                ['slot_id' => 'a', 'window_start' => 'x', 'window_end' => 'x', 'minimum_order_value' => 1],
                ['slot_id' => 'b', 'window_start' => '2026-12-17T21:00:00+01:00', 'window_end' => '2026-12-17T22:00:00+01:00', 'cut_off_time' => '2026-12-16T23:00:00+01:00', 'minimum_order_value' => 4500],
            ],
            'items' => [['display_price' => 447, 'items' => [['type' => 'ORDER_ARTICLE', 'id' => 's1', 'name' => 'Brood', 'price' => 149, 'unit_quantity' => '800 gram', 'image_ids' => [$this->hash], 'decorators' => [['type' => 'QUANTITY', 'quantity' => 3]]]]]],
        ]);

        $cart = $this->getJson('/picnic/cart')->assertOk()->json('cart');

        $this->assertSame([3, 1134, 3366, '2026-12-17T21:00:00+01:00'], [$cart['count'], $cart['total_cents'], $cart['missing_cents'], $cart['slot']['start']]);
        $this->assertSame(['Brood', 3, 447], [$cart['items'][0]['name'], $cart['items'][0]['quantity'], $cart['items'][0]['line_total_cents']]);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/cart/'));

        config(['picnic.cart_enabled' => false]);
        $this->app->forgetInstance(PicnicClient::class);
        $this->getJson('/picnic/cart')->assertForbidden();
    }

    public function test_product_can_be_removed_from_the_cart(): void
    {
        $this->fake('/cart', ['total_price' => 149, 'items' => [['display_price' => 149, 'items' => [['type' => 'ORDER_ARTICLE', 'id' => 's1', 'name' => 'Brood', 'price' => 149]]]]]);

        $this->deleteJson('/picnic/cart/items/s1', ['count' => 2])->assertOk()->assertJsonPath('cart.items.0.quantity', 1);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cart/remove_product') && $r['product_id'] === 's1' && $r['count'] === 2);
    }

    public function test_nothing_is_removed_without_a_count_while_busy_or_when_disabled(): void
    {
        $this->fake('/cart', []);

        $this->deleteJson('/picnic/cart/items/s1')->assertStatus(422);

        $lock = Cache::lock('picnic.cart', 60);
        $lock->get();
        $this->deleteJson('/picnic/cart/items/s1', ['count' => 1])->assertStatus(409);
        $lock->release();

        config(['picnic.cart_enabled' => false]);
        $this->app->forgetInstance(PicnicClient::class);
        $this->deleteJson('/picnic/cart/items/s1', ['count' => 1])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_recipe_photos_go_through_the_proxy(): void
    {
        Storage::fake('local');
        Http::fake(['*/static/images/recipes/*' => Http::response('webp', 200, ['Content-Type' => 'image/webp'])]);

        $this->get("/picnic/recipe-images/{$this->hash}")->assertOk()->assertHeader('Content-Type', 'image/webp');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), "/recipes/{$this->hash}/600x600.webp"));
        $this->get('/picnic/recipe-images/not-a-hash')->assertNotFound();
    }
}
