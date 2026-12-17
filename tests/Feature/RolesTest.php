<?php

namespace Tests\Feature;

use App\Models\ShoppingList;
use App\Services\Access;
use App\Services\Picnic\PicnicClient;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['access.pin' => '', 'picnic.username' => '', 'picnic.password' => '']);
        Http::fake(['*/user/login' => Http::response(['second_factor_authentication_required' => false], 200, ['x-picnic-auth' => 't'])]);
    }

    private function signInAs(string $role): void
    {
        $access = app(Access::class);
        $access->setPin(Access::ADMIN, '111111');
        $access->setPin(Access::WORKER, '222222');
        $this->withCookie(Access::COOKIE, $access->proof($role))->withCredentials();
    }

    public function test_setup_opens_once_on_this_computer(): void
    {
        $this->get('/')->assertRedirect('/setup');
        $this->get('/setup')->assertOk()->assertSee('Kies twee pincodes');
        $this->postJson('/setup/done')->assertNoContent();
        $this->get('/')->assertOk();
    }

    public function test_setup_does_not_open_on_other_devices(): void
    {
        $this->signInAs(Access::ADMIN);
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.65'])->get('/')->assertOk()->assertSee('API-sleutels');
    }

    public function test_a_proxy_on_this_computer_does_not_count_as_this_computer(): void
    {
        $this->withHeader('X-Forwarded-For', '203.0.113.9')->get('/setup')->assertForbidden();
    }

    public function test_each_pin_opens_its_own_role(): void
    {
        $this->signInAs(Access::ADMIN);
        $access = app(Access::class);

        foreach (['111111' => Access::ADMIN, '222222' => Access::WORKER] as $pin => $role) {
            $this->post('/pin', ['pin' => (string) $pin])->assertRedirect('/')->assertCookie(Access::COOKIE, $access->proof($role));
        }
        $this->post('/pin', ['pin' => '333333'])->assertSessionHasErrors('pin');
    }

    public function test_a_worker_can_order_but_not_manage(): void
    {
        $this->signInAs(Access::WORKER);
        $list = ShoppingList::create(['name' => 'Week']);

        $this->get('/')->assertOk()->assertSee('Afmelden')->assertDontSee('API-sleutels')->assertDontSee('Deze lijst verwijderen');
        $this->getJson('/lists')->assertOk();
        $this->getJson('/favorites')->assertOk();
        $this->postJson('/lists', ['name' => 'Nieuw'])->assertCreated();

        $this->get('/setup')->assertRedirect('/');
        $forbidden = [
            ['GET', '/account'], ['POST', '/account/pins'], ['POST', '/account/picnic'], ['POST', '/account/picnic/code'],
            ['POST', '/account/picnic/verify'], ['DELETE', '/account/picnic'], ['GET', '/account/keys'], ['POST', '/account/keys'],
            ['DELETE', '/account/keys/1'], ['GET', '/setup'], ['POST', '/setup/done'],
            ['DELETE', "/lists/{$list->id}"], ['DELETE', '/lists/999'], ['DELETE', '/picnic/cart/items/s1'],
        ];
        foreach ($forbidden as [$method, $url]) {
            $this->json($method, $url)->assertForbidden()->assertJsonPath('message', 'Alleen de beheerder kan dit doen.');
        }
        $this->assertModelExists($list);
        Http::assertNothingSent();
    }

    public function test_changing_pins(): void
    {
        $this->postJson('/account/pins', ['worker_pin' => '222222'])->assertStatus(422);
        $this->postJson('/account/pins', ['admin_pin' => '12345'])->assertStatus(422);
        $this->postJson('/account/pins', ['admin_pin' => '111111', 'worker_pin' => '111111'])->assertStatus(422);

        $cookie = $this->postJson('/account/pins', ['admin_pin' => '111111', 'worker_pin' => '222222'])
            ->assertOk()->assertJson(['pin_set' => true, 'worker_pin_set' => true])->getCookie(Access::COOKIE);
        $this->getJson('/account')->assertUnauthorized();

        $this->withCookie(Access::COOKIE, $cookie->getValue())->withCredentials();
        $this->postJson('/account/pins', ['admin_pin' => '222222'])->assertStatus(422);
        $this->postJson('/account/pins', ['worker_pin' => '111111'])->assertStatus(422);

        // A changed PIN signs out the devices that used the old one.
        $this->postJson('/account/pins', ['admin_pin' => '444444'])->assertOk();
        $this->getJson('/account')->assertUnauthorized();

        $stored = DB::table('settings')->pluck('value')->implode(' ');
        $this->assertStringNotContainsString('444444', $stored);
    }

    public function test_a_picnic_account_is_linked_only_over_a_private_connection(): void
    {
        $this->signInAs(Access::ADMIN);
        $data = ['email' => 'piet@example.com', 'password' => 'heel-geheim'];

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.65'])->postJson('/account/picnic', $data)->assertForbidden();
        $this->assertNull(app(Settings::class)->get('picnic_username'));

        $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson('/account/picnic', $data)
            ->assertOk()->assertJson(['email' => 'p•••@example.com', 'connected' => false]);
        $this->assertStringNotContainsString('heel-geheim', $response->getContent());
        $this->assertStringNotContainsString('heel-geheim', DB::table('settings')->pluck('value')->implode(' '));

        // The linked account is the one that logs in.
        app(PicnicClient::class)->startLogin();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/user/login') && $r['key'] === 'piet@example.com' && $r['secret'] === md5('heel-geheim'));
    }

    public function test_favourites_are_kept_once_and_can_be_removed(): void
    {
        $product = ['picnic_product_id' => 's1', 'name' => 'Melk', 'price_cents' => 159, 'unit_quantity' => '1 liter', 'image_id' => null];

        $this->postJson('/favorites', $product)->assertOk();
        $this->postJson('/favorites', $product)->assertOk()->assertJsonCount(1, 'products')->assertJsonPath('products.0.name', 'Melk');
        $this->getJson('/low-products')->assertJsonCount(0, 'products');
        $this->deleteJson('/favorites/s1')->assertOk()->assertJsonCount(0, 'products');
    }
}
