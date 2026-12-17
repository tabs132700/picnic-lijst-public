<?php

namespace Tests\Feature;

use App\Models\ShoppingList;
use App\Services\Access;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** What a list put in the Picnic cart, its status, and what was ordered before. */
class ListCartTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> a cart that really changes */
    private array $cart = [];

    private bool $broken = false;

    /** @var list<array<string, mixed>> */
    private array $deliveries = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['access.pin' => '', 'picnic.username' => 'test@example.com', 'picnic.password' => 'secret', 'picnic.cart_enabled' => true]);
        app(Settings::class)->set('setup_done', '1');
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $path = preg_replace('#^.*/api/\d+#', '', $r->url());
            if ($path === '/user/login') {
                return Http::response([], 200, ['x-picnic-auth' => 'token-1']);
            }
            if ($this->broken) {
                return Http::response('<html>Bad gateway</html>', 502);
            }
            if ($path === '/cart/add_product' || $path === '/cart/remove_product') {
                $change = $path === '/cart/add_product' ? $r['count'] : -$r['count'];
                $this->cart[$r['product_id']] = max(0, ($this->cart[$r['product_id']] ?? 0) + $change);
            }

            return Http::response(match ($path) {
                '/deliveries/summary' => $this->deliveries,
                '/deliveries/d1' => ['orders' => [$this->order(['s1' => 4])]],
                '/deliveries/d2' => ['orders' => [['total_price' => 2500, ...$this->order(['s2' => 1])]]],
                default => $this->order($this->cart),
            });
        });
    }

    /** @param array<string, int> $products */
    private function order(array $products): array
    {
        $products = array_filter($products);

        return ['type' => 'ORDER', 'items' => [['type' => 'ORDER_LINE', 'items' => array_map(
            fn ($id, $n) => ['type' => 'ORDER_ARTICLE', 'id' => $id, 'decorators' => [['type' => 'QUANTITY', 'quantity' => $n]]],
            array_keys($products), $products,
        )]]];
    }

    /** @param array<string, int> $products */
    private function makeList(array $products): ShoppingList
    {
        $list = ShoppingList::create(['name' => 'Week']);
        foreach ($products as $id => $quantity) {
            $list->items()->create(['picnic_product_id' => $id, 'name' => $id, 'price_cents' => 100, 'quantity' => $quantity]);
        }

        return $list;
    }

    private function asWorker(): void
    {
        $access = app(Access::class);
        $access->setPin(Access::ADMIN, '111111');
        $access->setPin(Access::WORKER, '222222');
        $this->withCookie(Access::COOKIE, $access->proof(Access::WORKER))->withCredentials();
    }

    public function test_deleting_from_a_list_takes_out_only_what_that_list_put_in(): void
    {
        $this->cart = ['s1' => 5];
        $list = $this->makeList(['s1' => 2, 's2' => 3]);
        $this->postJson("/lists/{$list->id}/cart")->assertJsonPath('added', 5);
        [$one, $two] = $list->items()->get()->all();

        $this->deleteJson("/lists/{$list->id}/items/{$one->id}")->assertOk()->assertJsonPath('cart', ['removed' => 2, 'failed' => false, 'kept' => false]);
        $this->assertSame(5, $this->cart['s1']);

        // One less on the list is one less in the cart; one more changes nothing.
        $this->patchJson("/lists/{$list->id}/items/{$two->id}", ['quantity' => 1])->assertJsonPath('cart.removed', 2)->assertJsonPath('list.items.0.in_cart', 1);
        $this->patchJson("/lists/{$list->id}/items/{$two->id}", ['quantity' => 4])->assertJsonPath('cart', null);
        $this->assertSame(1, $this->cart['s2']);

        $this->deleteJson("/lists/{$list->id}")->assertOk()->assertJsonPath('cart.removed', 1);
        $this->assertSame(['s1' => 5, 's2' => 0], $this->cart);
    }

    public function test_a_list_never_sent_to_the_cart_leaves_the_cart_alone(): void
    {
        $this->cart = ['s1' => 5];
        $list = $this->makeList(['s1' => 2]);

        $this->deleteJson("/lists/{$list->id}/items/{$list->items->first()->id}")->assertOk()->assertJsonPath('cart', null);
        $this->deleteJson("/lists/{$list->id}")->assertNoContent();
        Http::assertNothingSent();
    }

    public function test_after_an_order_an_old_list_no_longer_owns_what_is_in_the_cart(): void
    {
        $old = $this->makeList(['s1' => 2]);
        $this->postJson("/lists/{$old->id}/cart")->assertOk();
        $this->cart = []; // ordered in the Picnic app
        $new = $this->makeList(['s1' => 3]);
        $this->postJson("/lists/{$new->id}/cart")->assertOk();

        $this->deleteJson("/lists/{$old->id}")->assertNoContent();
        $this->assertSame(3, $this->cart['s1']);
        $this->postJson("/lists/{$new->id}/copy")->assertJsonPath('list.items.0.in_cart', 0);
    }

    public function test_it_says_so_when_picnic_does_not_answer_and_a_worker_cannot_empty_the_cart(): void
    {
        $list = $this->makeList(['s1' => 1, 's2' => 1]);
        $this->postJson("/lists/{$list->id}/cart")->assertOk();
        [$one, $two] = $list->items()->get()->all();

        $this->broken = true;
        $this->deleteJson("/lists/{$list->id}/items/{$one->id}")->assertOk()->assertJsonPath('cart.failed', true)->assertJsonCount(1, 'list.items');
        $this->broken = false;

        $this->asWorker();
        $this->deleteJson("/lists/{$list->id}/items/{$two->id}")->assertOk()->assertJsonPath('cart.kept', true);
        $this->assertSame(['s1' => 1, 's2' => 1], $this->cart);
        $this->getJson('/picnic/bought')->assertForbidden();
        $this->getJson('/account/spending')->assertForbidden();
        $this->putJson("/lists/{$list->id}/status", ['status' => 'done'])->assertForbidden();
    }

    public function test_a_finished_list_is_not_sent_and_the_standard_order_is_never_finished(): void
    {
        $list = $this->makeList(['s1' => 1]);
        $url = "/lists/{$list->id}";

        $this->putJson("{$url}/status", ['status' => 'weg'])->assertStatus(422);
        $this->putJson("{$url}/status", ['status' => 'cancelled'])->assertOk()->assertJsonPath('list.status', 'cancelled');
        $this->getJson('/lists')->assertJsonPath('lists.0.status', 'cancelled');
        $this->postJson("{$url}/cart")->assertStatus(422);
        $this->postJson("{$url}/copy")->assertJsonPath('list.status', 'open');

        $this->putJson("{$url}/standard", ['on' => true])->assertJsonPath('list.status', 'open');
        $this->putJson("{$url}/status", ['status' => 'done'])->assertStatus(422);
        $this->postJson("{$url}/cart")->assertOk();
    }

    public function test_what_is_in_the_cart_or_was_ordered_lately_is_known(): void
    {
        $this->cart = ['s9' => 2];
        $slot = fn (int $days) => ['window_start' => now()->addDays($days)->toIso8601String()];
        $this->deliveries = [
            ['delivery_id' => 'd1', 'status' => 'COMPLETED', 'slot' => $slot(-3)],
            ['delivery_id' => 'old', 'status' => 'COMPLETED', 'slot' => $slot(-40)],
            ['delivery_id' => 'no', 'status' => 'CANCELLED', 'slot' => $slot(1)],
        ];

        $this->getJson('/picnic/bought')->assertOk()
            ->assertJsonPath('cart', ['s9' => 2])
            ->assertJsonPath('ordered', ['s1' => ['quantity' => 4, 'at' => $slot(-3)['window_start']]]);
    }

    public function test_spending_is_counted_from_the_orders(): void
    {
        $this->travelTo('2026-12-17 12:00');
        $this->getJson('/account/spending')->assertOk()->assertJsonPath('spending.deliveries', 0)->assertJsonPath('spending.average_cents', null);
        $this->travel(10)->minutes();

        $slot = fn (string $day) => ['window_start' => "{$day}T18:00:00.000+01:00"];
        $this->deliveries = [
            ['delivery_id' => 'a', 'status' => 'COMPLETED', 'slot' => $slot('2024-03-01'), 'orders' => [['total_price' => 1000]]],
            ['delivery_id' => 'b', 'status' => 'COMPLETED', 'slot' => $slot('2026-11-20'), 'orders' => [['total_price' => 4000, 'status' => 'COMPLETED'], ['total_price' => 900, 'status' => 'CANCELLED']]],
            ['delivery_id' => 'd2', 'status' => 'COMPLETED', 'slot' => $slot('2026-11-30')], // its amount is only in the order itself
            ['delivery_id' => 'd1', 'status' => 'CURRENT', 'slot' => $slot('2026-12-18')], // no amount anywhere
            ['delivery_id' => 'c', 'status' => 'CANCELLED', 'slot' => $slot('2026-12-01'), 'orders' => [['total_price' => 9999]]],
        ];

        $spending = $this->getJson('/account/spending')->assertOk()->json('spending');
        $this->assertSame([4, 7500, 3250, 14, 1], [$spending['deliveries'], $spending['total_cents'], $spending['average_cents'], $spending['every_days'], $spending['unknown']]);
        $this->assertCount(12, $spending['months']);
        $this->assertSame([['month' => '2026-11', 'cents' => 6500], ['month' => '2026-12', 'cents' => 0]], array_slice($spending['months'], -2));
    }
}
