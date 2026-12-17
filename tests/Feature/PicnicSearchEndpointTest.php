<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PicnicSearchEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['picnic.username' => 'test@example.com', 'picnic.password' => 'secret']);
        Http::preventStrayRequests();
    }

    public function test_search_returns_products_as_json(): void
    {
        Http::fake([
            '*/user/login' => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
            '*/pages/search-page-results*' => Http::response(
                json_decode(file_get_contents(base_path('tests/Fixtures/search_page_style.json')), true),
            ),
        ]);

        $this->getJson('/picnic/search?q=koffie')
            ->assertOk()
            ->assertJsonPath('query', 'koffie')
            ->assertJsonCount(2, 'products')
            ->assertJsonPath('products.0.id', 's1016222')
            ->assertJsonPath('products.0.price_cents', 799)
            ->assertJsonPath('products.0.unit_quantity', '500 gram')
            ->assertJsonPath('products.0.image_src', route('picnic.image', 'cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66'));
    }

    public function test_network_error_becomes_a_friendly_dutch_json_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $response = $this->getJson('/picnic/search?q=koffie')
            ->assertStatus(503)
            ->assertExactJson(['message' => 'Picnic is nu niet bereikbaar, probeer het later opnieuw.']);

        $this->assertArrayNotHasKey('trace', $response->json());
        $this->assertArrayNotHasKey('exception', $response->json());
    }

    public function test_two_factor_is_reported_in_dutch(): void
    {
        Http::fake(['*/user/login' => Http::response(['second_factor_authentication_required' => true], 200, ['x-picnic-auth' => 't'])]);

        $this->getJson('/picnic/search?q=koffie')
            ->assertStatus(502)
            ->assertJsonPath('message', 'De app is niet ingelogd bij Picnic. Log opnieuw in op de pagina Account.');
    }

    public function test_search_input_is_validated(): void
    {
        Http::fake();

        $this->getJson('/picnic/search?q=k')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['q' => 'Typ minstens 2 tekens om te zoeken.']);

        $this->getJson('/picnic/search')->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->getJson('/picnic/search?q='.str_repeat('a', 101))->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_search_is_throttled(): void
    {
        Http::fake([
            '*/user/login' => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
            '*/pages/search-page-results*' => Http::response(['body' => []]),
        ]);

        for ($i = 0; $i < 30; $i++) {
            $this->getJson('/picnic/search?q=koffie')->assertOk();
        }

        $this->getJson('/picnic/search?q=koffie')
            ->assertStatus(429)
            ->assertJsonPath('message', 'Even rustig aan: te veel zoekopdrachten. Probeer het over een minuutje opnieuw.');
    }

    public function test_loading_product_images_does_not_use_up_the_search_limit(): void
    {
        Storage::fake('local');
        Http::fake([
            '*/user/login' => Http::response([], 200, ['x-picnic-auth' => 'token-1']),
            '*/pages/search-page-results*' => Http::response(['body' => []]),
            '*/static/images/*' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png']),
        ]);

        // Four searches with 30 photos each.
        for ($i = 0; $i < 120; $i++) {
            $this->get("/picnic/images/abc{$i}")->assertOk();
        }

        $this->getJson('/picnic/search?q=koffie')->assertOk();
    }

    public function test_images_are_proxied_and_stored(): void
    {
        Storage::fake('local');
        $id = 'cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66';
        Http::fake([
            "storefront-prod.nl.picnicinternational.com/static/images/{$id}/medium.png" => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png']),
        ]);

        $this->get("/picnic/images/{$id}")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get("/picnic/images/{$id}")->assertOk();

        $this->assertSame('PNGDATA', Storage::disk('local')->get("picnic-images/{$id}-medium.png"));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => ! $r->hasHeader('x-picnic-auth'));

        $this->get('/picnic/images/not-valid!')->assertNotFound();
    }
}
