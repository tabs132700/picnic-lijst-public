<?php

namespace Tests\Feature;

use App\Models\ShoppingList;
use App\Services\Picnic\PicnicClient;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PicnicCartTest extends TestCase
{
    use RefreshDatabase;

    private ShoppingList $list;

    protected function setUp(): void
    {
        parent::setUp();

        config(['picnic.username' => 'test@example.com', 'picnic.password' => 'secret', 'picnic.cart_enabled' => true]);
        app(Settings::class)->set('setup_done', '1');
        Http::preventStrayRequests();

        $this->list = ShoppingList::create(['name' => 'Week']);
        $this->list->items()->create(['picnic_product_id' => 's1', 'name' => 'Melk', 'price_cents' => 159, 'quantity' => 2]);
        $this->list->items()->create(['picnic_product_id' => 's2', 'name' => 'Brood', 'price_cents' => 149, 'quantity' => 1]);
    }

    private function cart(array $quantities): array
    {
        return ['type' => 'ORDER', 'items' => [['type' => 'ORDER_LINE', 'items' => array_map(
            fn ($id, $n) => ['type' => 'ORDER_ARTICLE', 'id' => $id, 'decorators' => [['type' => 'QUANTITY', 'quantity' => $n]]],
            array_keys($quantities), $quantities,
        )]]];
    }

    private function fakeCart(array $before, array $after, mixed $add = null): void
    {
        Http::fake([
            '*/user/login' => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
            '*/cart/add_product' => $add ?? Http::response($this->cart([])),
            '*/cart' => Http::sequence()->push($this->cart($before))->push($this->cart($after)),
        ]);
    }

    public function test_list_is_added_on_top_of_the_existing_cart(): void
    {
        $this->fakeCart(['s1' => 1], ['s1' => 3, 's2' => 1]);

        $this->postJson("/lists/{$this->list->id}/cart")->assertOk()->assertExactJson(['added' => 3, 'missing' => []]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cart/add_product') && $r->data() === ['product_id' => 's1', 'count' => 2]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cart/add_product') && $r->data() === ['product_id' => 's2', 'count' => 1]);
    }

    public function test_products_that_did_not_arrive_are_reported(): void
    {
        $this->fakeCart([], ['s2' => 1], Http::sequence()->push(['error' => ['code' => 'UNAVAILABLE']], 400)->push($this->cart(['s2' => 1])));

        $this->postJson("/lists/{$this->list->id}/cart")
            ->assertOk()
            ->assertExactJson(['added' => 1, 'missing' => [['name' => 'Melk', 'quantity' => 2]]]);
    }

    public function test_lost_connection_warns_to_check_the_app(): void
    {
        $carts = 0;
        Http::fake(function (Request $r) use (&$carts) {
            return match (true) {
                str_ends_with($r->url(), '/user/login') => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
                str_ends_with($r->url(), '/cart') && $carts++ === 0 => Http::response($this->cart([])),
                default => throw new ConnectionException('timeout'),
            };
        });

        $response = $this->postJson("/lists/{$this->list->id}/cart")->assertStatus(502);
        $this->assertStringContainsString('kijk eerst in de Picnic-app', $response->json('message'));
    }

    public function test_disabled_empty_and_concurrent_transfers_do_not_call_picnic(): void
    {
        Http::fake();
        $url = "/lists/{$this->list->id}/cart";

        $lock = Cache::lock('picnic.cart', 10);
        $lock->get();
        $this->postJson($url)->assertStatus(409);
        $lock->release();

        $this->postJson('/lists/'.ShoppingList::create(['name' => 'Leeg'])->id.'/cart')->assertStatus(422);

        $this->get('/')->assertSee('In Picnic-winkelmand zetten');
        config(['picnic.cart_enabled' => false]);
        $this->app->forgetInstance(PicnicClient::class);
        $this->get('/')->assertDontSee('In Picnic-winkelmand zetten');
        $this->postJson($url)->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_list_can_be_copied(): void
    {
        Http::fake();

        $this->postJson("/lists/{$this->list->id}/copy")
            ->assertCreated()
            ->assertJsonPath('list.name', 'Week (kopie)')
            ->assertJsonPath('list.item_count', 3)
            ->assertJsonPath('list.total_cents', 467);

        $this->assertSame(3, $this->list->fresh()->itemCount());
        Http::assertNothingSent();
    }
}
