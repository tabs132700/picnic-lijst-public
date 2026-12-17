<?php

namespace App\Services\Picnic;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Server-side client for Picnic's unofficial storefront API.
 *
 * Endpoints, headers and payloads follow python-picnic-api2
 * (github.com/codesalatdev/python-picnic-api), the maintained fork of
 * MikeBrink/python-picnic-api.
 */
class PicnicClient
{
    public const AUTH_HEADER = 'x-picnic-auth';

    public const TOKEN_CACHE_KEY = 'picnic.auth_token';

    public const DEVICE_CACHE_KEY = 'picnic.device_id';

    /** Token from a login that still has to be confirmed with a 2FA code. */
    public const PENDING_TOKEN_CACHE_KEY = 'picnic.pending_auth_token';

    private const PENDING_TOKEN_TTL = 900;

    /** Set while only a person can log in, so requests do not keep trying the password. */
    public const SIGNED_OUT_CACHE_KEY = 'picnic.signed_out';

    public const TWO_FACTOR_CHANNELS = ['SMS', 'EMAIL'];

    /** Body error codes the library treats as "not authenticated". */
    private const AUTH_ERROR_CODES = ['AUTH_ERROR', 'AUTH_INVALID_CRED'];

    /** Image sizes supported by Picnic's image CDN (per the library helper). */
    public const IMAGE_SIZES = ['small', 'medium', 'regular', 'large', 'extra-large'];

    private readonly PicnicResponseParser $parser;

    private readonly PicnicPageParser $pages;

    /**
     * @param  array<string, mixed>  $config  the "picnic" config array
     */
    public function __construct(
        private readonly array $config,
        private readonly Cache $cache,
        private readonly StringEncrypter $encrypter,
    ) {
        $this->parser = new PicnicResponseParser(fn (string $imageId) => $this->imageUrl($imageId));
        $this->pages = new PicnicPageParser($this->parser);
    }

    public function baseUrl(): string
    {
        return sprintf($this->config['base_url'], $this->country(), $this->config['api_version']);
    }

    public function cartEnabled(): bool
    {
        return (bool) ($this->config['cart_enabled'] ?? false);
    }

    /**
     * Build an image URL as the library's get_image() helper does:
     * {static}/images/{id}/{size}.{webp|png}; webp only exists for "tile-*" sizes,
     * and not for every product, so the default is a png size.
     */
    public function imageUrl(string $imageId, string $size = 'medium'): string
    {
        $sizes = [...self::IMAGE_SIZES, ...array_map(fn ($s) => "tile-$s", self::IMAGE_SIZES)];

        if (! in_array($size, $sizes, true)) {
            throw new InvalidArgumentException("Unknown Picnic image size [$size].");
        }

        $extension = str_starts_with($size, 'tile-') ? 'webp' : 'png';

        return sprintf($this->config['image_base_url'], $this->country())."/{$imageId}/{$size}.{$extension}";
    }

    /**
     * Search products. Results are cached per term.
     *
     * @return list<PicnicProduct>
     */
    public function search(string $term): array
    {
        $term = trim(preg_replace('/\s+/u', ' ', $term) ?? '');

        if (mb_strlen($term) < 2) {
            throw new InvalidArgumentException('Search term must be at least 2 characters.');
        }

        $key = 'picnic.search.'.sha1($this->country().'|'.mb_strtolower($term));

        $rows = $this->cache->remember($key, (int) $this->config['search_cache_ttl'], function () use ($term) {
            $json = $this->request('GET', '/pages/search-page-results', query: ['search_term' => $term]);

            return array_map(
                fn (PicnicProduct $p) => $p->toArray(),
                $this->parser->parseSearch($json, (int) $this->config['search_max_results']),
            );
        });

        return array_map(fn (array $row) => PicnicProduct::fromArray($row), $rows);
    }

    /**
     * Product details, or null when the page could not be understood.
     */
    public function product(string $id): ?PicnicProduct
    {
        $this->assertProductId($id);

        $json = $this->request('GET', '/pages/product-details-page-root', query: [
            'id' => $id,
            'show_category_action' => 'true',
        ]);

        return $this->parser->parseProduct($json, $id);
    }

    /**
     * Ingredients, allergens, nutrition and photos of one product. Cached like
     * a search; null when the page could not be understood.
     *
     * @return array<string, mixed>|null
     */
    public function productDetails(string $id): ?array
    {
        $this->assertProductId($id);

        $key = 'picnic.details.'.sha1($this->country().'|'.$id);

        return $this->cache->remember($key, (int) $this->config['search_cache_ttl'], function () use ($id) {
            $json = $this->request('GET', '/pages/product-details-page-root', query: [
                'id' => $id,
                'show_category_action' => 'true',
            ]);
            $product = $this->parser->parseProduct($json, $id);
            $details = $this->parser->parseDetails($json);

            if ($product === null && array_filter($details) === []) {
                return null;
            }

            return [
                'id' => $id,
                ...$details,
                'diet' => DietaryInfo::from($details, $product->name ?? ''),
            ];
        });
    }

    /**
     * A known product as it is sold today. Found through a search, because only
     * search results carry the offers; the product page is the fallback.
     */
    public function currentProduct(string $id, string $name): ?PicnicProduct
    {
        foreach ($this->search(mb_substr($name, 0, 100)) as $product) {
            if ($product->id === $id) {
                return $product;
            }
        }

        $row = $this->cache->remember(
            'picnic.product.'.sha1($this->country().'|'.$id),
            (int) $this->config['search_cache_ttl'],
            fn () => $this->product($id)?->toArray(),
        );

        return $row === null ? null : PicnicProduct::fromArray($row);
    }

    /**
     * The product with this number under its barcode, or null when Picnic does
     * not know it. Uses the public address behind the QR codes Picnic prints: it
     * redirects to the product, so no session is sent and nothing is followed.
     */
    public function productByBarcode(string $gtin): ?PicnicProduct
    {
        if (! preg_match('/^[0-9]{8,14}$/', $gtin)) {
            throw new InvalidArgumentException('Invalid barcode.');
        }

        $country = $this->country();

        $id = $this->cache->remember("picnic.barcode.{$country}.{$gtin}", 86400, function () use ($country, $gtin) {
            try {
                $response = $this->http()->withoutRedirecting()
                    ->get("https://gtin-resolver-prod.{$country}.picnicinternational.com/qr/gtin/{$gtin}");
            } catch (ConnectionException $e) {
                throw new PicnicException('Could not connect to Picnic (barcode).', previous: $e);
            }

            if (! $response->redirect() && $response->status() !== 404) {
                throw new PicnicException("Unexpected answer from Picnic (barcode, HTTP {$response->status()}).");
            }

            return preg_match('/product-detail;id=(s?[0-9]{1,15})\b/', $response->header('Location'), $match) ? $match[1] : '';
        });

        return $id === '' ? null : $this->product($id);
    }

    /**
     * Main categories, or the subcategories of one of them.
     *
     * @return list<array{id: string, name: string, image_id: ?string}>
     */
    public function categories(?string $parent = null): array
    {
        return $this->cachedPage(
            $parent === null ? 'empty-search-page-root' : 'L1-category-page-root',
            $parent === null ? [] : ['category_id' => $parent],
            (int) $this->config['browse_cache_ttl'],
            fn (array $json) => $this->pages->parseCategories($json, $parent === null ? 1 : 2),
        );
    }

    /**
     * Products in one subcategory.
     *
     * @return list<PicnicProduct>
     */
    public function categoryProducts(string $category): array
    {
        $rows = $this->cachedPage(
            'L2-category-page-root',
            ['category_id' => $category],
            (int) $this->config['search_cache_ttl'],
            fn (array $json) => array_map(fn (PicnicProduct $p) => $p->toArray(), $this->parser->parseSearch($json, 120)),
        );

        return array_map(fn (array $row) => PicnicProduct::fromArray($row), $rows);
    }

    /**
     * Products that say halal in their own name. Picnic's search also returns
     * look-alikes (ayran, Turkish pizza) that make no such claim; those are left out.
     *
     * @return list<PicnicProduct>
     */
    public function halalProducts(): array
    {
        $rows = $this->cachedPage(
            'search-page-results',
            ['search_term' => 'halal'],
            (int) $this->config['search_cache_ttl'],
            fn (array $json) => array_values(array_filter(
                array_map(fn (PicnicProduct $p) => $p->toArray(), $this->parser->parseSearch($json, 200)),
                fn (array $row) => preg_match('/(?<!niet |non-|non )\bhalal\b/iu', $row['name']) === 1,
            )),
        );

        return array_map(fn (array $row) => PicnicProduct::fromArray($row), $rows);
    }

    /**
     * Picnic's current recipe suggestions, or recipes matching a search term.
     *
     * @return list<array<string, mixed>>
     */
    public function recipes(?string $term = null): array
    {
        return $this->cachedPage(
            $term === null ? 'cookbook-page-content' : 'search-page-results',
            $term === null ? [] : ['search_term' => mb_strtolower($term), 'page_context' => 'MEALS', 'is_recipe' => 'true'],
            (int) $this->config['browse_cache_ttl'],
            fn (array $json) => $this->pages->parseRecipes($json, (int) $this->config['search_max_results']),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function recipe(string $id, int $portions): ?array
    {
        return $this->cachedPage(
            'selling-group-details-page',
            ['selling_group_id' => $id, 'portions' => $portions],
            (int) $this->config['search_cache_ttl'],
            fn (array $json) => $this->pages->parseRecipe($json, $id),
        );
    }

    /**
     * Products on offer: Picnic's own pick from its home page, or everything on
     * offer in one main category. Offers for paying Family members only are left out.
     *
     * @return list<PicnicProduct>
     */
    public function deals(?string $category = null): array
    {
        $rows = $this->cachedPage(
            $category === null ? 'home_page_root' : 'L2-promotion-category-page-root',
            $category === null ? [] : ['l1CategoryId' => $category],
            (int) $this->config['deals_cache_ttl'],
            fn (array $json) => array_values(array_filter(
                array_map(fn (PicnicProduct $p) => $p->toArray(), $this->parser->parseSearch($json, 300)),
                fn (array $row) => $row['promotion'] !== null && ! str_starts_with($row['promotion'], 'Family'),
            )),
        );

        return array_map(fn (array $row) => PicnicProduct::fromArray($row), $rows);
    }

    /**
     * The next delivery that has been ordered, or null.
     *
     * @return array{start: string, end: string}|null
     */
    public function nextDelivery(): ?array
    {
        return $this->pages->parseNextDelivery($this->request('POST', '/deliveries/summary', json: ['CURRENT']));
    }

    /**
     * Products in orders that are still coming or came in the last two weeks,
     * keyed by product id, with the latest delivery of each.
     *
     * @return array<string, array{quantity: int, at: string}>
     */
    public function recentOrders(): array
    {
        return $this->cache->remember('picnic.recent-orders', 120, function () {
            $deliveries = $this->pages->parseRecentDeliveries($this->request('POST', '/deliveries/summary', json: []), now()->subDays(14)->getTimestamp());
            $products = [];

            foreach (array_slice($deliveries, 0, 5) as ['id' => $delivery, 'at' => $at]) {
                foreach ($this->parser->parseCartQuantities($this->request('GET', "/deliveries/{$delivery}")) as $id => $quantity) {
                    $products[$id] ??= ['quantity' => $quantity, 'at' => $at];
                }
            }

            return $products;
        });
    }

    /**
     * Every delivery of the account and what it cost.
     *
     * @return list<array{at: string, cents: int|null}>
     */
    public function deliveryTotals(): array
    {
        return $this->cache->remember('picnic.delivery-totals', 300, function () {
            $deliveries = $this->pages->parseRecentDeliveries($this->request('POST', '/deliveries/summary', json: []), 0);
            $lookups = 20; // at most, for orders whose amount is not in the summary

            return array_map(function (array $delivery) use (&$lookups) {
                $cents = $delivery['cents'];
                if ($cents === null && $lookups-- > 0) {
                    $cents = $this->pages->orderTotal($this->request('GET', "/deliveries/{$delivery['id']}"));
                }

                return ['at' => $delivery['at'], 'cents' => $cents];
            }, $deliveries);
        });
    }

    /**
     * The account's current Picnic cart. Read-only and never cached.
     *
     * @return array<string, mixed>
     */
    public function cart(): array
    {
        if (! $this->cartEnabled()) {
            throw new PicnicCartDisabledException;
        }

        return $this->pages->parseCart($this->request('GET', '/cart'));
    }

    private function cachedPage(string $page, array $query, int $ttl, callable $parse): ?array
    {
        $key = 'picnic.page.'.sha1($this->country().'|'.$page.'|'.json_encode($query));

        return $this->cache->remember($key, $ttl, fn () => $parse($this->request('GET', "/pages/{$page}", query: $query)));
    }

    /**
     * Add a product to the account's Picnic cart. Only allowed when
     * PICNIC_CART_ENABLED=true. Returns the raw cart JSON.
     *
     * @return array<mixed>
     */
    public function addToCart(string $id, int $count = 1): array
    {
        if (! $this->cartEnabled()) {
            throw new PicnicCartDisabledException;
        }

        $this->assertProductId($id);

        if ($count < 1 || $count > 999) {
            throw new InvalidArgumentException('Count must be between 1 and 999.');
        }

        return $this->request('POST', '/cart/add_product', json: [
            'product_id' => $id,
            'count' => $count,
        ]);
    }

    /**
     * Take some of a product out of the account's Picnic cart.
     */
    public function removeFromCart(string $id, int $count): void
    {
        if (! $this->cartEnabled()) {
            throw new PicnicCartDisabledException;
        }

        $this->assertProductId($id);

        if ($count < 1 || $count > 999) {
            throw new InvalidArgumentException('Count must be between 1 and 999.');
        }

        $this->request('POST', '/cart/remove_product', json: [
            'product_id' => $id,
            'count' => $count,
        ]);
    }

    /**
     * Quantities currently in the account's Picnic cart, keyed by product id.
     *
     * @return array<string, int>
     */
    public function cartQuantities(): array
    {
        if (! $this->cartEnabled()) {
            throw new PicnicCartDisabledException;
        }

        return $this->parser->parseCartQuantities($this->request('GET', '/cart'));
    }

    /**
     * Fetch a product image server-side (so the browser never talks to Picnic).
     *
     * @return array{body: string, content_type: string}
     */
    public function fetchImage(string $imageId, string $size = 'medium'): array
    {
        if (! preg_match('/^[A-Za-z0-9]{1,128}$/', $imageId)) {
            throw new InvalidArgumentException('Invalid image id.');
        }

        return $this->download($this->imageUrl($imageId, $size), $imageId);
    }

    /**
     * Fetch several images at the same time. Ones that fail are left out: they
     * are tried again when the browser asks for them.
     *
     * @param  list<string>  $productImages
     * @param  list<string>  $recipeImages
     * @return array<string, string> image id => contents
     */
    public function fetchImages(array $productImages, array $recipeImages): array
    {
        $urls = [];
        foreach ($productImages as $id) {
            $urls[$id] = $this->imageUrl($id);
        }
        foreach ($recipeImages as $id) {
            $urls[$id] = $this->recipeImageUrl($id);
        }

        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (string $id) => $pool->as($id)
                ->withUserAgent((string) $this->config['user_agent'])
                ->connectTimeout((int) $this->config['connect_timeout'])
                ->timeout((int) $this->config['timeout'])
                ->accept('image/*')
                ->get($urls[$id]),
            array_map(strval(...), array_keys($urls)),
        ));

        $bodies = [];
        foreach ($responses as $id => $response) {
            if ($response instanceof Response && $response->successful() && str_starts_with((string) $response->header('Content-Type'), 'image/')) {
                $bodies[$id] = $response->body();
            }
        }

        return $bodies;
    }

    private function recipeImageUrl(string $imageId, bool $large = false): string
    {
        $base = sprintf($this->config['image_base_url'], $this->country());

        return "{$base}/recipes/{$imageId}/".($large ? '1000x1000' : '600x600').'.webp';
    }

    /**
     * Recipe photos have their own folder and sizes.
     *
     * @return array{body: string, content_type: string}
     */
    public function fetchRecipeImage(string $imageId, bool $large = false): array
    {
        if (! preg_match('/^[0-9a-f]{64}$/', $imageId)) {
            throw new InvalidArgumentException('Invalid image id.');
        }

        return $this->download($this->recipeImageUrl($imageId, $large), $imageId);
    }

    /**
     * @return array{body: string, content_type: string}
     */
    private function download(string $url, string $imageId): array
    {
        try {
            $response = $this->http()->accept('image/*')->get($url);
        } catch (ConnectionException $e) {
            Log::warning('Picnic image request failed', ['image_id' => $imageId, 'error' => $e->getMessage()]);

            throw new PicnicException('Could not reach Picnic image server.', previous: $e);
        }

        $contentType = (string) $response->header('Content-Type');

        if (! $response->successful() || ! str_starts_with($contentType, 'image/')) {
            Log::warning('Picnic image request failed', ['image_id' => $imageId, 'status' => $response->status()]);

            throw new PicnicException("Picnic image request failed with HTTP {$response->status()}.");
        }

        return ['body' => $response->body(), 'content_type' => $contentType];
    }

    /**
     * Log in and cache the token. Public so it can be triggered explicitly
     * (e.g. to check credentials); normally called automatically.
     */
    public function login(?string $staleToken = null): string
    {
        try {
            return $this->cache->lock('picnic.login', 20)->block(15, function () use ($staleToken) {
                // Another request may have logged in while we waited for the lock.
                $current = $this->cachedToken();
                if ($current !== null && $current !== $staleToken) {
                    return $current;
                }

                if ($this->cache->has(self::SIGNED_OUT_CACHE_KEY)) {
                    throw PicnicAuthException::twoFactorRequired();
                }

                [$token, $needsTwoFactor] = $this->performLogin();

                if ($needsTwoFactor) {
                    $this->cache->forever(self::SIGNED_OUT_CACHE_KEY, true);
                    Log::warning('Picnic login requires second-factor authentication');

                    throw PicnicAuthException::twoFactorRequired();
                }

                $this->storeToken($token);

                return $token;
            });
        } catch (LockTimeoutException $e) {
            throw new PicnicException('Timed out waiting for another Picnic login.', previous: $e);
        }
    }

    public function forgetToken(): void
    {
        $this->cache->forget(self::TOKEN_CACHE_KEY);
    }

    /** Whether a session is stored; does not contact Picnic. */
    public function isConnected(): bool
    {
        return $this->cachedToken() !== null;
    }

    /** Log out until somebody logs in again with startLogin(). */
    public function disconnect(): void
    {
        $this->cache->forever(self::SIGNED_OUT_CACHE_KEY, true);
        $this->cache->forget(self::PENDING_TOKEN_CACHE_KEY);
        $this->forgetToken();
    }

    /**
     * Start an interactive login. Returns false when no 2FA code is needed (the
     * login is complete), or true after asking Picnic to send a code; finish
     * with verifyTwoFactorCode().
     */
    public function startLogin(string $channel = 'SMS'): bool
    {
        if (! in_array($channel, self::TWO_FACTOR_CHANNELS, true)) {
            throw new InvalidArgumentException("Unknown 2FA channel [$channel].");
        }

        [$token, $needsTwoFactor] = $this->performLogin();

        if (! $needsTwoFactor) {
            $this->storeToken($token);
            $this->cache->forget(self::SIGNED_OUT_CACHE_KEY);

            return false;
        }

        $token = $this->sendTwoFactor('/user/2fa/generate', ['channel' => $channel], $token);
        $this->cache->put(self::PENDING_TOKEN_CACHE_KEY, $this->encrypter->encryptString($token), self::PENDING_TOKEN_TTL);

        return true;
    }

    /**
     * Confirm the login started by startLogin() with the code Picnic sent.
     */
    public function verifyTwoFactorCode(string $code): void
    {
        $pending = $this->readToken(self::PENDING_TOKEN_CACHE_KEY);

        if ($pending === null) {
            throw new PicnicAuthException('No pending Picnic 2FA login.', PicnicAuthException::REASON_NO_PENDING_LOGIN);
        }

        $token = $this->sendTwoFactor('/user/2fa/verify', ['otp' => $code], $pending);

        $this->storeToken($token);
        $this->cache->forget(self::PENDING_TOKEN_CACHE_KEY);
        $this->cache->forget(self::SIGNED_OUT_CACHE_KEY);
    }

    /**
     * 2FA endpoints answer with an empty body on success, or an error object
     * (possibly with HTTP 200). Returns the token to use from here on.
     *
     * @param  array<string, string>  $json
     */
    private function sendTwoFactor(string $path, array $json, string $token): string
    {
        $response = $this->send('POST', $path, $token, [], $json, storeRefreshedToken: false);
        $code = data_get($response->json(), 'error.code');

        if (! $response->successful() || is_string($code)) {
            Log::warning('Picnic 2FA request failed', ['path' => $path, 'status' => $response->status(), 'code' => $code]);

            if ($code === 'OTP_NOT_VALID') {
                throw new PicnicAuthException('Picnic rejected the 2FA code.', PicnicAuthException::REASON_INVALID_CODE);
            }

            throw new PicnicAuthException("Picnic 2FA request {$path} failed (HTTP {$response->status()}, code ".($code ?? 'none').').');
        }

        return $response->header(self::AUTH_HEADER) ?: $token;
    }

    /**
     * @return array{0: string, 1: bool} the token and whether it still needs a 2FA code
     */
    private function performLogin(): array
    {
        $username = (string) ($this->config['username'] ?? '');
        $password = (string) ($this->config['password'] ?? '');

        if ($username === '' || $password === '') {
            throw new PicnicAuthException(
                'PICNIC_USERNAME and PICNIC_PASSWORD must be set.',
                PicnicAuthException::REASON_MISSING_CREDENTIALS,
            );
        }

        $path = '/user/login';

        $response = $this->send('POST', $path, null, [], [
            'key' => $username,
            'secret' => md5($password),
            'client_id' => $this->config['client_id'],
        ]);

        $body = $response->json();

        if ($response->status() === 401 || $this->hasAuthErrorCode($body)) {
            Log::warning('Picnic login rejected', ['status' => $response->status(), 'code' => data_get($body, 'error.code')]);

            throw new PicnicAuthException('Picnic rejected the login credentials.', PicnicAuthException::REASON_INVALID_CREDENTIALS);
        }

        if (! $response->successful()) {
            Log::warning('Picnic login failed', ['status' => $response->status()]);

            throw new PicnicException("Picnic login failed with HTTP {$response->status()}.");
        }

        $token = $response->header(self::AUTH_HEADER);

        if ($token === '') {
            Log::warning('Picnic login response had no auth token header', ['status' => $response->status()]);

            throw new PicnicException('Picnic login succeeded but returned no auth token.');
        }

        return [$token, data_get($body, 'second_factor_authentication_required') === true];
    }

    /**
     * Authenticated request. On an auth failure (HTTP 401 or an AUTH_* error
     * body), log in once more and retry once; a second failure throws.
     *
     * @param  array<string, scalar>  $query
     * @param  array<string, mixed>|null  $json
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $query = [], ?array $json = null): array
    {
        $token = $this->cachedToken() ?? $this->login();

        $response = $this->send($method, $path, $token, $query, $json);

        if ($this->isAuthFailure($response)) {
            Log::info('Picnic session expired, logging in again', ['path' => $path]);

            $this->forgetToken();
            $token = $this->login($token);
            $response = $this->send($method, $path, $token, $query, $json);

            if ($this->isAuthFailure($response)) {
                $this->forgetToken();
                Log::warning('Picnic rejected a fresh session token', ['path' => $path, 'status' => $response->status()]);

                throw new PicnicAuthException('Picnic rejected the request after logging in again.');
            }
        }

        return $this->decode($response, $method, $path);
    }

    /**
     * @param  array<string, scalar>  $query
     * @param  array<string, mixed>|null  $json
     */
    private function send(string $method, string $path, ?string $token, array $query = [], ?array $json = null, bool $storeRefreshedToken = true): Response
    {
        $request = $this->http()
            ->baseUrl($this->baseUrl())
            ->withHeaders([
                'Content-Type' => 'application/json; charset=UTF-8',
                'x-picnic-agent' => (string) $this->config['agent'],
                'x-picnic-did' => $this->deviceId(),
            ]);

        if ($token !== null) {
            $request->withHeaders([self::AUTH_HEADER => $token]);
        }

        try {
            $response = $method === 'GET'
                ? $request->get($path, $query)
                : $request->withQueryParameters($query)->post($path, $json ?? []);
        } catch (ConnectionException $e) {
            Log::warning('Picnic request failed: connection error', ['method' => $method, 'path' => $path, 'error' => $e->getMessage()]);

            throw new PicnicException("Could not connect to Picnic ({$method} {$path}).", previous: $e);
        } catch (Throwable $e) {
            Log::error('Picnic request failed: unexpected error', ['method' => $method, 'path' => $path, 'exception' => $e::class]);

            throw new PicnicException("Unexpected error calling Picnic ({$method} {$path}).", previous: $e);
        }

        // Like the library: Picnic may hand out a refreshed token on any response.
        $newToken = $response->header(self::AUTH_HEADER);
        if ($storeRefreshedToken && $token !== null && $newToken !== '' && $newToken !== $token && $response->successful()) {
            $this->storeToken($newToken);
        }

        return $response;
    }

    /**
     * @return array<mixed>
     */
    private function decode(Response $response, string $method, string $path): array
    {
        if (! $response->successful()) {
            Log::warning('Picnic request failed: HTTP error', [
                'method' => $method,
                'path' => $path,
                'status' => $response->status(),
                'body' => Str::limit($response->body(), 300),
            ]);

            throw new PicnicException("Picnic returned HTTP {$response->status()} for {$method} {$path}.");
        }

        $json = $response->json();

        if (! is_array($json)) {
            Log::warning('Picnic request failed: response is not JSON', [
                'method' => $method,
                'path' => $path,
                'status' => $response->status(),
                'content_type' => $response->header('Content-Type'),
                'body' => Str::limit($response->body(), 200),
            ]);

            throw new PicnicException("Picnic returned an unexpected (non-JSON) response for {$method} {$path}.");
        }

        if (is_string(data_get($json, 'error.code'))) {
            Log::warning('Picnic request failed: error in body', [
                'method' => $method,
                'path' => $path,
                'code' => data_get($json, 'error.code'),
            ]);

            throw new PicnicException('Picnic returned error '.data_get($json, 'error.code')." for {$method} {$path}.");
        }

        return $json;
    }

    private function isAuthFailure(Response $response): bool
    {
        return $response->status() === 401 || $this->hasAuthErrorCode($response->json());
    }

    private function hasAuthErrorCode(mixed $body): bool
    {
        return is_array($body) && in_array(data_get($body, 'error.code'), self::AUTH_ERROR_CODES, true);
    }

    private function http(): PendingRequest
    {
        return Http::timeout((int) $this->config['timeout'])
            ->connectTimeout((int) $this->config['connect_timeout'])
            ->withUserAgent((string) $this->config['user_agent']);
    }

    private function cachedToken(): ?string
    {
        return $this->readToken(self::TOKEN_CACHE_KEY);
    }

    private function readToken(string $key): ?string
    {
        $encrypted = $this->cache->get($key);

        if (! is_string($encrypted)) {
            return null;
        }

        try {
            return $this->encrypter->decryptString($encrypted);
        } catch (DecryptException) {
            $this->cache->forget($key);

            return null;
        }
    }

    private function storeToken(string $token): void
    {
        $this->cache->put(self::TOKEN_CACHE_KEY, $this->encrypter->encryptString($token), (int) $this->config['token_ttl']);
    }

    /**
     * Picnic identifies an "app install" by x-picnic-did. The library generates
     * a random one because Picnic started blocking static ids; we keep ours
     * stable per installation so it matches the cached token.
     */
    private function deviceId(): string
    {
        return $this->cache->rememberForever(self::DEVICE_CACHE_KEY, fn () => strtoupper(bin2hex(random_bytes(8))));
    }

    private function country(): string
    {
        return strtolower((string) $this->config['country']);
    }

    private function assertProductId(string $id): void
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            throw new InvalidArgumentException('Invalid Picnic product id.');
        }
    }
}
