<?php

namespace Tests\Feature;

use App\Services\Picnic\PicnicAuthException;
use App\Services\Picnic\PicnicCartDisabledException;
use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\PicnicException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class PicnicClientTest extends TestCase
{
    private const BASE = 'https://storefront-prod.nl.picnicinternational.com/api/15';

    private const PASSWORD = 'super-geheim-wachtwoord';

    /** @var list<array{message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'picnic.username' => 'test@example.com',
            'picnic.password' => self::PASSWORD,
            'picnic.country' => 'nl',
            'picnic.api_version' => '15',
            'picnic.cart_enabled' => false,
        ]);

        Http::preventStrayRequests();

        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = ['message' => $e->message, 'context' => $e->context];
        });
    }

    protected function tearDown(): void
    {
        // Whatever happened in a test, secrets must never reach the log.
        $all = json_encode($this->logged);
        $this->assertStringNotContainsString(self::PASSWORD, $all);
        $this->assertStringNotContainsString(md5(self::PASSWORD), $all);
        $this->assertStringNotContainsString('token-', $all);

        parent::tearDown();
    }

    private function client(): PicnicClient
    {
        return $this->app->make(PicnicClient::class);
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/{$name}")), true, flags: JSON_THROW_ON_ERROR);
    }

    private function loginResponse(string $token)
    {
        return Http::response(['user_id' => 'u1', 'second_factor_authentication_required' => false], 200, ['x-picnic-auth' => $token]);
    }

    public function test_login_extracts_the_token_from_the_header_and_caches_it_encrypted(): void
    {
        Http::fake([
            self::BASE.'/user/login' => $this->loginResponse('token-abc'),
            self::BASE.'/pages/search-page-results*' => Http::response($this->fixture('search_page_style.json')),
        ]);

        $this->assertSame('token-abc', $this->client()->login());

        $cached = Cache::get(PicnicClient::TOKEN_CACHE_KEY);
        $this->assertIsString($cached);
        $this->assertNotSame('token-abc', $cached, 'token must be stored encrypted');
        $this->assertSame('token-abc', Crypt::decryptString($cached));

        // Login request matches the library: md5 secret, client_id, headers.
        Http::assertSent(function (Request $request) {
            return $request->url() === self::BASE.'/user/login'
                && $request->method() === 'POST'
                && $request['key'] === 'test@example.com'
                && $request['secret'] === md5(self::PASSWORD)
                && $request['client_id'] === 30100
                && $request->hasHeader('User-Agent', 'okhttp/4.9.0')
                && $request->hasHeader('x-picnic-agent', '30100;1.206.1-#15408')
                && preg_match('/^[0-9A-F]{16}$/', $request->header('x-picnic-did')[0] ?? '') === 1
                && ! $request->hasHeader('x-picnic-auth');
        });

        // Later calls reuse the cached token instead of logging in again.
        $this->client()->search('koffie');
        $this->client()->search('thee');

        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/user/login')));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'search-page-results')
            && $r->hasHeader('x-picnic-auth', 'token-abc'));
    }

    public function test_a_401_triggers_one_relogin_and_a_retry(): void
    {
        Http::fake([
            self::BASE.'/user/login' => Http::sequence()
                ->push(['user_id' => 'u1'], 200, ['x-picnic-auth' => 'token-old'])
                ->push(['user_id' => 'u1'], 200, ['x-picnic-auth' => 'token-new']),
            self::BASE.'/pages/search-page-results*' => Http::sequence()
                ->push(['error' => ['code' => 'AUTH_ERROR']], 401)
                ->push($this->fixture('search_page_style.json'), 200),
        ]);

        $products = $this->client()->search('koffie');

        $this->assertCount(2, $products);
        $searches = Http::recorded(fn (Request $r) => str_contains($r->url(), 'search-page-results'))->values();
        $this->assertCount(2, $searches);
        $this->assertTrue($searches[0][0]->hasHeader('x-picnic-auth', 'token-old'));
        $this->assertTrue($searches[1][0]->hasHeader('x-picnic-auth', 'token-new'));
        $this->assertSame('token-new', Crypt::decryptString(Cache::get(PicnicClient::TOKEN_CACHE_KEY)));
    }

    public function test_an_auth_error_body_without_401_also_triggers_a_relogin(): void
    {
        Http::fake([
            self::BASE.'/user/login' => $this->loginResponse('token-1'),
            self::BASE.'/pages/search-page-results*' => Http::sequence()
                ->push(['error' => ['code' => 'AUTH_ERROR', 'message' => 'expired']], 200)
                ->push($this->fixture('search_old_style.json'), 200),
        ]);

        $this->assertCount(3, $this->client()->search('koffie'));
        $this->assertCount(2, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/user/login')));
    }

    public function test_a_second_401_after_relogin_throws(): void
    {
        Http::fake([
            self::BASE.'/user/login' => $this->loginResponse('token-x'),
            self::BASE.'/pages/search-page-results*' => Http::response(['error' => ['code' => 'AUTH_ERROR']], 401),
        ]);

        try {
            $this->client()->search('koffie');
            $this->fail('Expected PicnicAuthException');
        } catch (PicnicAuthException $e) {
            $this->assertSame(PicnicAuthException::REASON_UNAUTHORIZED, $e->reason);
        }

        // Exactly one retry, no loop.
        $this->assertCount(2, Http::recorded(fn (Request $r) => str_contains($r->url(), 'search-page-results')));
        $this->assertCount(2, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/user/login')));
        $this->assertNull(Cache::get(PicnicClient::TOKEN_CACHE_KEY));
    }

    public function test_two_factor_requirement_throws_a_clear_auth_exception(): void
    {
        Http::fake([
            self::BASE.'/user/login' => Http::response([
                'user_id' => 'u1',
                'second_factor_authentication_required' => true,
                'show_second_factor_authentication_intro' => false,
            ], 200, ['x-picnic-auth' => 'token-2fa']),
        ]);

        try {
            $this->client()->login();
            $this->fail('Expected PicnicAuthException');
        } catch (PicnicAuthException $e) {
            $this->assertSame(PicnicAuthException::REASON_TWO_FACTOR_REQUIRED, $e->reason);
            $this->assertStringContainsString('2FA', $e->getMessage());
            $this->assertStringContainsString('tweestapsverificatie', $e->userMessage());
        }

        $this->assertNull(Cache::get(PicnicClient::TOKEN_CACHE_KEY));
    }

    public function test_invalid_credentials_throw_an_auth_exception(): void
    {
        Http::fake([
            self::BASE.'/user/login' => Http::response(['error' => ['code' => 'AUTH_INVALID_CRED', 'message' => 'Invalid credentials']], 401),
        ]);

        $this->expectException(PicnicAuthException::class);

        $this->client()->login();
    }

    public function test_missing_credentials_throw_without_calling_picnic(): void
    {
        config(['picnic.username' => null]);
        Http::fake();

        $this->expectException(PicnicAuthException::class);

        try {
            $this->client()->search('koffie');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_network_errors_are_wrapped(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->expectException(PicnicException::class);

        $this->client()->login();
    }

    public function test_server_errors_and_non_json_are_wrapped(): void
    {
        Http::fake([
            self::BASE.'/user/login' => $this->loginResponse('token-1'),
            self::BASE.'/pages/search-page-results?search_term=kaas' => Http::response('<html>Bad gateway</html>', 502),
            self::BASE.'/pages/search-page-results?search_term=melk' => Http::response('<html>Hi</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        foreach (['kaas', 'melk'] as $term) {
            try {
                $this->client()->search($term);
                $this->fail("Expected PicnicException for {$term}");
            } catch (PicnicException $e) {
                $this->assertNotInstanceOf(PicnicAuthException::class, $e);
            }
        }
    }

    public function test_search_results_are_cached_per_term_and_short_terms_are_rejected(): void
    {
        Http::fake([
            self::BASE.'/user/login' => $this->loginResponse('token-1'),
            self::BASE.'/pages/search-page-results*' => Http::response($this->fixture('search_page_style.json')),
        ]);

        $first = $this->client()->search('Koffie');
        $second = $this->client()->search('  koffie ');

        $this->assertEquals($first, $second);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'search-page-results')));
        Http::assertSent(fn (Request $r) => $r->url() === self::BASE.'/pages/search-page-results?search_term=Koffie');

        $this->expectException(InvalidArgumentException::class);
        $this->client()->search('k');
    }

    public function test_product_details_are_parsed(): void
    {
        Http::fake([
            self::BASE.'/user/login' => $this->loginResponse('token-1'),
            self::BASE.'/pages/product-details-page-root*' => Http::response($this->fixture('product_details_page.json')),
        ]);

        $product = $this->client()->product('s1016222');

        $this->assertSame('Aromatico filterkoffie', $product?->name);
        $this->assertSame(799, $product?->priceCents);
        $this->assertSame(
            'https://storefront-prod.nl.picnicinternational.com/static/images/ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33/tile-medium.webp',
            $product?->imageUrl,
        );
        Http::assertSent(fn (Request $r) => $r->url() === self::BASE.'/pages/product-details-page-root?id=s1016222&show_category_action=true');
    }

    public function test_add_to_cart_is_blocked_unless_enabled(): void
    {
        Http::fake();

        try {
            $this->client()->addToCart('s1016222', 2);
            $this->fail('Expected PicnicCartDisabledException');
        } catch (PicnicCartDisabledException) {
            Http::assertNothingSent();
        }
    }

    public function test_add_to_cart_posts_like_the_library_when_enabled(): void
    {
        config(['picnic.cart_enabled' => true]);
        Http::fake([
            self::BASE.'/user/login' => $this->loginResponse('token-1'),
            self::BASE.'/cart/add_product' => Http::response(['type' => 'ORDER', 'items' => []]),
        ]);

        $this->client()->addToCart('s1016222', 2);

        Http::assertSent(fn (Request $r) => $r->url() === self::BASE.'/cart/add_product'
            && $r->method() === 'POST'
            && $r->data() === ['product_id' => 's1016222', 'count' => 2]
            && $r->hasHeader('x-picnic-auth', 'token-1'));
    }
}
