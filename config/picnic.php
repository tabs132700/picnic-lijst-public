<?php

/*
|--------------------------------------------------------------------------
| Picnic (unofficial API)
|--------------------------------------------------------------------------
|
| Picnic has no public API. These values mirror what the community library
| python-picnic-api2 (codesalatdev/python-picnic-api, a maintained fork of
| MikeBrink/python-picnic-api) sends. Picnic can change them at any time.
|
*/

return [

    'username' => env('PICNIC_USERNAME'),
    'password' => env('PICNIC_PASSWORD'),

    'country' => strtolower((string) env('PICNIC_COUNTRY', 'nl')),
    'api_version' => (string) env('PICNIC_API_VERSION', '15'),

    // Cart writes are off unless explicitly enabled.
    'cart_enabled' => (bool) env('PICNIC_CART_ENABLED', false),

    // https://storefront-prod.{country}.picnicinternational.com/api/{version}
    'base_url' => 'https://storefront-prod.%s.picnicinternational.com/api/%s',

    // https://storefront-prod.{country}.picnicinternational.com/static/images/{id}/{size}.{ext}
    'image_base_url' => 'https://storefront-prod.%s.picnicinternational.com/static/images',

    // Values taken from the library source (client.py / session.py).
    'client_id' => 30100,
    'user_agent' => 'okhttp/4.9.0',
    // The library pins this app version on purpose: newer agents get the
    // /pages/ endpoints in a different (React Server Components) format.
    'agent' => '30100;1.206.1-#15408',

    'timeout' => 10,
    'connect_timeout' => 5,

    // Seconds.
    'token_ttl' => 60 * 60 * 24 * 7,
    // The browser keeps a search for 10 more minutes, so prices are at most an hour old.
    'search_cache_ttl' => 60 * 50,
    'deals_cache_ttl' => 60 * 60,
    'browse_cache_ttl' => 60 * 60 * 6, // categories and recipe lists rarely change
    'search_max_results' => 30,

];
