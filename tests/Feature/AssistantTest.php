<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\ShoppingList;
use App\Services\Picnic\PicnicClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The PIN must not matter here: other apps only have a key.
        config(['access.pin' => '482913', 'picnic.cart_enabled' => false]);
        Http::fake();
    }

    private function withKey(): void
    {
        $this->withToken(ApiKey::issue('Test'));
    }

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params]);
    }

    public function test_keys_are_shown_once_and_limited(): void
    {
        config(['access.pin' => '']);
        $this->postJson('/account/keys', ['name' => ''])->assertStatus(422);
        $key = $this->postJson('/account/keys', ['name' => 'Claude'])->assertOk()->json('new_key');

        $this->assertStringStartsWith('cbs_', $key);
        $list = $this->getJson('/account/keys')->assertJsonPath('new_key', null)->assertJsonPath('keys.0.name', 'Claude');
        $this->assertStringNotContainsString($key, $list->getContent());
        $this->assertStringNotContainsString(hash('sha256', $key), $list->getContent());
        $this->assertDatabaseMissing('api_keys', ['hash' => $key]);

        $this->withToken($key)->getJson('/api/v1/tools')->assertOk();
        $this->deleteJson('/account/keys/'.$list->json('keys.0.id'))->assertJsonCount(0, 'keys');
        $this->withToken($key)->getJson('/api/v1/tools')->assertUnauthorized();

        foreach (range(1, 5) as $i) {
            $this->postJson('/account/keys', ['name' => "App {$i}"])->assertOk();
        }
        $this->postJson('/account/keys', ['name' => 'App 6'])->assertStatus(422);
    }

    public function test_nothing_works_without_a_valid_key(): void
    {
        $this->getJson('/api/v1/tools')->assertUnauthorized()->assertJsonPath('error.code', 'unauthorized');
        $this->postJson('/api/v1/tools/get_lists')->assertUnauthorized();
        $this->rpc('tools/list')->assertUnauthorized();

        foreach (range(1, 17) as $i) {
            $this->withToken("cbs_wrong{$i}")->getJson('/api/v1/tools')->assertUnauthorized();
        }
        $this->getJson('/api/v1/tools')->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_a_key_does_not_open_the_rest_of_the_app(): void
    {
        $this->withKey();
        $this->getJson('/account')->assertUnauthorized();
        $this->getJson('/lists')->assertUnauthorized();
    }

    public function test_a_key_has_a_limit_per_minute(): void
    {
        $this->withKey();
        foreach (range(1, 60) as $i) {
            $this->getJson('/api/v1/tools')->assertOk();
        }
        $this->getJson('/api/v1/tools')->assertTooManyRequests()->assertJsonPath('error.code', 'rate_limited');
    }

    public function test_the_api_fills_a_list(): void
    {
        $this->withKey();
        $this->mock(PicnicClient::class, function ($mock) {
            $mock->shouldReceive('cartEnabled')->andReturn(false);
            $mock->shouldReceive('product')->with('s404')->andReturn(null);
        });

        $id = $this->postJson('/api/v1/tools/create_list', ['name' => 'Feest'])->assertOk()->json('result.list.id');
        ShoppingList::find($id)->addProduct(['picnic_product_id' => 's1', 'name' => 'Melk', 'price_cents' => 159], 2);

        $this->postJson('/api/v1/tools/get_lists')->assertOk()
            ->assertJsonPath('result.lists.0.total_cents', 318)->assertJsonPath('result.lists.0.items.0.count', 2);

        $this->postJson('/api/v1/tools/add_to_list', ['list_id' => $id, 'product_id' => 's404'])->assertStatus(400)->assertJsonPath('error.code', 'invalid_input');
        $this->postJson('/api/v1/tools/add_to_list', ['list_id' => 999, 'product_id' => 's1'])->assertStatus(400);
        $this->postJson('/api/v1/tools/search_products', ['query' => 'a'])->assertStatus(400);
        $this->postJson('/api/v1/tools/nope')->assertNotFound()->assertJsonPath('error.code', 'unknown_tool');
    }

    public function test_cart_tools_do_not_exist_when_the_cart_is_off(): void
    {
        $this->withKey();
        $this->assertNotContains('add_to_cart', $this->getJson('/api/v1/tools')->json('result.tools.*.name'));
        $this->postJson('/api/v1/tools/add_to_cart', ['product_id' => 's1'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_cart_tools_exist_when_the_cart_is_on(): void
    {
        config(['picnic.cart_enabled' => true]);
        $this->withKey();
        $this->assertContains('add_to_cart', $this->getJson('/api/v1/tools')->json('result.tools.*.name'));
    }

    public function test_the_mcp_conversation(): void
    {
        $this->withKey();
        $this->rpc('initialize', ['protocolVersion' => '2025-03-26'])->assertOk()
            ->assertJsonPath('id', 7)->assertJsonPath('result.protocolVersion', '2025-03-26');
        $this->rpc('initialize', ['protocolVersion' => '1999-01-01'])->assertJsonPath('result.protocolVersion', '2025-06-18');
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);

        $tools = $this->rpc('tools/list')->assertOk();
        $this->assertStringContainsString('"properties":{}', $tools->getContent());

        $this->rpc('tools/call', ['name' => 'create_list', 'arguments' => ['name' => 'Via AI']])->assertJsonPath('result.isError', false);
        $this->assertDatabaseHas('shopping_lists', ['name' => 'Via AI']);
        $this->rpc('tools/call', ['name' => 'create_list'])->assertOk()->assertJsonPath('result.isError', true);
        $this->rpc('tools/call', ['name' => 'nope'])->assertJsonPath('error.code', -32602);
        $this->rpc('nope')->assertJsonPath('error.code', -32601);
        $this->postJson('/mcp', [])->assertStatus(400);
        $this->get('/mcp')->assertStatus(405);
    }
}
