<?php

namespace Tests\Feature;

use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\PicnicProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

class OverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['picnic.username' => 'test@example.com', 'picnic.password' => 'secret', 'picnic.cart_enabled' => true]);
        Http::preventStrayRequests();
    }

    private function fake(string $path, array $response): void
    {
        Http::fake([
            '*/user/login' => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
            "*{$path}*" => Http::response($response),
        ]);
    }

    public function test_next_delivery_is_the_first_one_still_to_come(): void
    {
        $slot = fn (string $day) => ['window_start' => "2026-12-{$day}T18:00:00+01:00", 'window_end' => "2026-12-{$day}T19:00:00+01:00"];
        $this->fake('/deliveries/summary', [
            ['status' => 'CURRENT', 'slot' => $slot('20')],
            ['status' => 'CURRENT', 'slot' => $slot('18'), 'eta2' => ['start' => '2026-12-18T18:20:00+01:00', 'end' => '2026-12-18T18:40:00+01:00']],
            ['status' => 'CANCELLED', 'slot' => $slot('17')],
        ]);

        $this->getJson('/picnic/delivery')->assertOk()
            ->assertExactJson(['delivery' => ['start' => '2026-12-18T18:20:00+01:00', 'end' => '2026-12-18T18:40:00+01:00']]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/deliveries/summary') && $r->data() === ['CURRENT']);
    }

    public function test_no_delivery_is_not_an_error(): void
    {
        $this->fake('/deliveries/summary', []);

        $this->getJson('/picnic/delivery')->assertOk()->assertExactJson(['delivery' => null]);
    }

    public function test_deals_leave_out_normal_and_family_only_prices(): void
    {
        $tile = fn (string $id, array $deal) => [
            'analytics' => ['contexts' => [['data' => $deal]]],
            'content' => ['sellingUnit' => ['id' => $id, 'name' => "Product {$id}", 'display_price' => 200]],
        ];
        $this->fake('/pages/home_page_root', ['children' => [
            $tile('s1', ['template_id' => 'x']),
            $tile('s2', ['promotion_label' => '2 voor €3']),
            $tile('s3', ['promotion_label' => 'Family', 'strikethrough_price' => 250, 'show_strikethrough_price' => true]),
        ]]);

        $this->getJson('/picnic/deals')->assertOk()
            ->assertJsonCount(1, 'products')->assertJsonPath('products.0.id', 's2');
    }

    public function test_deals_of_one_category(): void
    {
        $this->fake('/pages/L2-promotion-category-page-root', ['children' => [[
            'analytics' => ['contexts' => [['data' => ['promotion_label' => '3 voor €5']]]],
            'content' => ['sellingUnit' => ['id' => 's1', 'name' => 'Mango', 'display_price' => 259]],
        ]]]);

        $this->getJson('/picnic/deals?category=21724')->assertOk()->assertJsonPath('products.0.promotion', '3 voor €5');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'l1CategoryId=21724'));
        $this->getJson('/picnic/deals?category=x/y')->assertStatus(422);
    }

    public function test_notes_can_be_added_and_removed(): void
    {
        $this->postJson('/notes', ['body' => ' Koffie is bijna op '])->assertOk()->assertJsonPath('notes.0.body', 'Koffie is bijna op');
        $id = $this->postJson('/notes', ['body' => 'Tweede'])->assertJsonPath('notes.0.body', 'Tweede')->json('notes.0.id');
        $this->postJson('/notes', ['body' => ''])->assertStatus(422);
        $this->postJson('/notes', ['body' => str_repeat('a', 501)])->assertStatus(422);
        $this->deleteJson("/notes/{$id}")->assertOk()->assertJsonCount(1, 'notes');
    }

    public function test_food_suggestions_only_need_an_airfryer_or_nothing(): void
    {
        $product = fn (string $id, string $name) => new PicnicProduct($id, $name, 499);
        $this->mock(PicnicClient::class, function (MockInterface $mock) use ($product) {
            $mock->shouldReceive('search')->andReturnUsing(fn (string $term) => match ($term) {
                'maaltijdsalade' => [$product('s1', 'Maaltijdsalade tonijn'), $product('s2', 'Rauwkost waldorf')],
                'sandwich' => [$product('s3', 'Heinz sandwichspread')],
                default => [$product('s4', 'Airfryer friet'), $product('s5', 'Oven & airfryer kipnuggets'), $product('s6', 'Kipkorn')],
            });
            $mock->shouldReceive('recipes')->andReturn(array_map(
                fn (array $r) => ['id' => $r[0], 'name' => $r[1], 'tagline' => null, 'time' => $r[2], 'image_id' => null],
                [['aa01', 'Kip uit de airfryer', '30 min'], ['aa02', 'Rijst uit de airfryer', '20 min'], ['aa03', 'Friet uit de airfryer', '1 uur 10 min'], ['aa04', 'Broodje bal', '10 min']],
            ));
            $mock->shouldReceive('recipe')->andReturnUsing(fn (string $id) => ['steps' => $id === 'aa01'
                ? ['Bak de kip 20 minuten in de airfryer.']
                : ['Kook de rijst in een pan.', 'Doe alles in de airfryer.']]);
        });

        $names = fn (string $type) => collect(range(0, 5))
            ->map(fn (int $turn) => $this->getJson("/picnic/suggestion?type={$type}&turn={$turn}")->assertOk()->json('suggestion.item.name'))
            ->unique()->values()->all();

        $this->assertSame(['Maaltijdsalade tonijn', 'Oven & airfryer kipnuggets'], $names('product'));
        $this->assertSame(['Kip uit de airfryer'], $names('recipe'));
        $this->getJson('/picnic/suggestion?type=anders')->assertStatus(422);
    }

    public function test_products_can_be_marked_as_running_low(): void
    {
        $product = ['picnic_product_id' => 's1', 'name' => 'Melk', 'price_cents' => 159, 'unit_quantity' => '2 liter', 'image_id' => 'abc'];

        $this->postJson('/low-products', $product)->assertOk();
        $this->postJson('/low-products', [...$product, 'price_cents' => 169])->assertOk()->assertJsonCount(1, 'products');
        $this->getJson('/low-products')->assertOk()->assertExactJson(['products' => [[
            'id' => 's1', 'name' => 'Melk', 'price_cents' => 169, 'unit_quantity' => '2 liter', 'image_id' => 'abc', 'image_src' => route('picnic.image', 'abc'),
        ]]]);
        $this->postJson('/low-products', ['name' => 'x'])->assertStatus(422);
        $this->deleteJson('/low-products/s1')->assertOk()->assertExactJson(['products' => []]);
    }
}
