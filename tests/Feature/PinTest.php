<?php

namespace Tests\Feature;

use App\Services\Access;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PinTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['access.pin' => '482913']);
        app(Settings::class)->set('setup_done', '1');
        Http::fake();
    }

    public function test_nothing_is_reachable_without_the_pin(): void
    {
        $this->get('/')->assertRedirect('/pin');
        $this->get('/picnic/images/abc')->assertRedirect('/pin');
        $this->getJson('/picnic/search?q=melk')->assertUnauthorized();
        $this->getJson('/picnic/products/s1')->assertUnauthorized();
        foreach (['categories', 'categories/21724', 'categories/21746/products', 'recipes', 'recipes/search?q=pasta', 'recipes/6ae05ff0', 'cart', 'deals', 'delivery', 'suggestion'] as $path) {
            $this->getJson("/picnic/{$path}")->assertUnauthorized();
        }
        $this->getJson('/lists')->assertUnauthorized();
        $this->getJson('/low-products')->assertUnauthorized();
        $this->getJson('/favorites')->assertUnauthorized();
        $this->get('/setup')->assertRedirect('/pin');
        $this->postJson('/setup/done')->assertUnauthorized();
        $this->postJson('/account/pins', ['admin_pin' => '999999'])->assertUnauthorized();
        $this->postJson('/account/picnic', ['email' => 'a@example.com', 'password' => 'x'])->assertUnauthorized();
        $this->getJson('/account/keys')->assertUnauthorized();
        $this->postJson('/account/keys', ['name' => 'x'])->assertUnauthorized();
        $this->deleteJson('/account/keys/1')->assertUnauthorized();
        $this->postJson('/picnic/images', ['products' => ['abc']])->assertUnauthorized();
        $this->getJson('/notes')->assertUnauthorized();
        $this->postJson('/notes', ['body' => 'x'])->assertUnauthorized();
        $this->deleteJson('/notes/1')->assertUnauthorized();
        $this->getJson('/account')->assertUnauthorized();
        $this->postJson('/account/picnic/code', ['channel' => 'SMS'])->assertUnauthorized();
        $this->postJson('/account/picnic/verify', ['code' => '123456'])->assertUnauthorized();
        $this->deleteJson('/account/picnic')->assertUnauthorized();
        $this->postJson('/lists/1/cart')->assertUnauthorized();
        $this->deleteJson('/picnic/cart/items/s1', ['count' => 1])->assertUnauthorized();
        $this->withCookie(Access::COOKIE, '482913')->get('/')->assertRedirect('/pin');
        Http::assertNothingSent();
    }

    public function test_the_right_pin_opens_the_app_until_it_changes(): void
    {
        $this->get('/pin')->assertOk()->assertSee('Pincode');
        $cookie = $this->post('/pin', ['pin' => '482913'])->assertRedirect('/')->getCookie(Access::COOKIE);

        $this->withCookie(Access::COOKIE, $cookie->getValue())->get('/')->assertOk();

        config(['access.pin' => '111111']);
        $this->get('/')->assertRedirect('/pin');
    }

    public function test_guessing_is_blocked_after_five_attempts(): void
    {
        foreach (range(1, 5) as $i) {
            $this->post('/pin', ['pin' => '000000'])->assertSessionHasErrors(['pin' => 'Deze pincode klopt niet.']);
        }

        $this->post('/pin', ['pin' => '482913'])
            ->assertSessionHasErrors(['pin' => 'Te vaak geprobeerd. Wacht 5 minuten.'])
            ->assertCookieMissing(Access::COOKIE);
    }

    public function test_without_a_pin_only_this_computer_gets_in(): void
    {
        config(['access.pin' => '']);

        $this->get('/')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])->get('/')->assertForbidden();
    }
}
