<?php

namespace App\Services\Picnic;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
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

    /** Body error codes the library treats as "not authenticated". */
    private const AUTH_ERROR_CODES = ['AUTH_ERROR', 'AUTH_INVALID_CRED'];

    /** Image sizes supported by Picnic's image CDN (per the library helper). */
    public const IMAGE_SIZES = ['small', 'medium', 'regular', 'large', 'extra-large'];

    private readonly PicnicResponseParser $parser;

    /**
     * @param  array<string, mixed>  $config  the "picnic" config array
     */
    public function __construct(
        private readonly array $config,
        private readonly Cache $cache,
        private readonly StringEncrypter $encrypter,
    ) {
        $this->parser = new PicnicResponseParser(fn (string $imageId) => $this->imageUrl($imageId));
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
     * {static}/images/{id}/{size}.{webp|png}; webp only exists for "tile-*" sizes.
     */
    public function imageUrl(string $imageId, string $size = 'tile-medium'): string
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

        if ($count < 1 || $count > 99) {
            throw new InvalidArgumentException('Count must be between 1 and 99.');
        }

        return $this->request('POST', '/cart/add_product', json: [
            'product_id' => $id,
            'count' => $count,
        ]);
    }

    /**
     * Fetch a product image server-side (so the browser never talks to Picnic).
     *
     * @return array{body: string, content_type: string}
     */
    public function fetchImage(string $imageId, string $size = 'tile-medium'): array
    {
        if (! preg_match('/^[A-Za-z0-9]{1,128}$/', $imageId)) {
            throw new InvalidArgumentException('Invalid image id.');
        }

        $url = $this->imageUrl($imageId, $size);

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
        $username = (string) ($this->config['username'] ?? '');
        $password = (string) ($this->config['password'] ?? '');

        if ($username === '' || $password === '') {
            throw new PicnicAuthException(
                'PICNIC_USERNAME and PICNIC_PASSWORD must be set.',
                PicnicAuthException::REASON_MISSING_CREDENTIALS,
            );
        }

        try {
            return $this->cache->lock('picnic.login', 20)->block(15, function () use ($username, $password, $staleToken) {
                // Another request may have logged in while we waited for the lock.
                $current = $this->cachedToken();
                if ($current !== null && $current !== $staleToken) {
                    return $current;
                }

                return $this->performLogin($username, $password);
            });
        } catch (LockTimeoutException $e) {
            throw new PicnicException('Timed out waiting for another Picnic login.', previous: $e);
        }
    }

    public function forgetToken(): void
    {
        $this->cache->forget(self::TOKEN_CACHE_KEY);
    }

    private function performLogin(string $username, string $password): string
    {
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

        if (is_array($body) && ($body['second_factor_authentication_required'] ?? false) === true) {
            Log::warning('Picnic login requires second-factor authentication');

            throw PicnicAuthException::twoFactorRequired();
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

        $this->storeToken($token);

        return $token;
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
    private function send(string $method, string $path, ?string $token, array $query = [], ?array $json = null): Response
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
        if ($token !== null && $newToken !== '' && $newToken !== $token && $response->successful()) {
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
        $encrypted = $this->cache->get(self::TOKEN_CACHE_KEY);

        if (! is_string($encrypted)) {
            return null;
        }

        try {
            return $this->encrypter->decryptString($encrypted);
        } catch (DecryptException) {
            $this->forgetToken();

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
