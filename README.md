# Picnic boodschappenlijst

Search Picnic products and build saved order lists. This is a Laravel 13 app
with Blade, vanilla JS and SQLite. **All Picnic traffic goes through the server.**
The browser only calls this app, and product images are proxied too.

> ## ⚠️ Unofficial API
>
> Picnic has **no public API**. This app uses the private storefront API that the
> Picnic mobile app uses, as documented by the community library
> [python-picnic-api2](https://github.com/codesalatdev/python-picnic-api), a
> maintained fork of [MikeBrink/python-picnic-api](https://github.com/MikeBrink/python-picnic-api).
> Endpoints, headers and response formats are undocumented. Picnic can
> **change or break them at any time, without notice**, and may block clients
> it does not recognise. Use it for personal use only, with your own account, and
> at your own risk.

## Setup

Requires PHP 8.3+, Composer and the `pdo_sqlite` extension. You don't need Node or a build
step: the front-end is plain JS and CSS in `public/`.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
# fill in PICNIC_USERNAME / PICNIC_PASSWORD in .env
php artisan serve
```

Open http://localhost:8000.

Run the tests (they never call Picnic; everything uses `Http::fake`):

```bash
php artisan test
```

## Environment variables

| Variable | Default | Meaning |
|---|---|---|
| `PICNIC_USERNAME` | – | Picnic account e-mail address |
| `PICNIC_PASSWORD` | – | Picnic password. The app sends only its MD5 hash, as the Picnic app does, and never logs it |
| `PICNIC_COUNTRY` | `nl` | Country code used in the host name (`storefront-prod.{country}.picnicinternational.com`) |
| `PICNIC_API_VERSION` | `15` | API version in the path (`/api/{version}`) |
| `PICNIC_CART_ENABLED` | `false` | Allows `PicnicClient::addToCart()`. Off by default and not connected to the UI |

Other values are in `config/picnic.php`: the client id, User-Agent, `x-picnic-agent`,
timeouts and cache lifetimes. They mirror the library and should only change if
Picnic changes them.

## How it works

- `App\Services\Picnic\PicnicClient` logs in with `POST /user/login`. The token
  comes from the `x-picnic-auth` response header. It is cached **encrypted** in
  the Laravel cache and sent on every call. When Picnic answers 401 (or an
  `AUTH_ERROR` / `AUTH_INVALID_CRED` body), the client logs in once more and
  retries once. A second failure throws `PicnicAuthException`.
- If Picnic asks for second-factor authentication (2FA), you get a clear
  `PicnicAuthException`. The app has no 2FA flow yet.
- Search uses `GET /pages/search-page-results?search_term=…`. The response is a
  nested, undocumented UI tree. `PicnicResponseParser` walks it recursively and
  collects every node that has `id`, `name` and `display_price`. It drops
  duplicates and keeps at most 30 results. Results are cached per term for 10
  minutes, and a search needs at least 2 characters.
- Saved list items store a **price snapshot** from the moment you added them.
  The range and prices depend on the delivery address of the Picnic account.
- Failures (network, non-2xx, unexpected JSON) become a `PicnicException`. The
  JSON endpoints turn it into a friendly Dutch message, such as "Picnic is nu
  niet bereikbaar, probeer het later opnieuw.", with no stack trace.

## Routes

| Method | Path | |
|---|---|---|
| GET | `/` | Page |
| GET | `/picnic/search?q=` | Search (JSON, `throttle:30,1`) |
| GET | `/picnic/images/{imageId}` | Image proxy (`throttle:120,1`, stored in `storage/app/private/picnic-images`) |
| GET/POST | `/lists` | List / create shopping lists |
| GET/PATCH/DELETE | `/lists/{list}` | Show / rename / delete |
| POST | `/lists/{list}/items` | Add item (increments quantity if already present) |
| PATCH/DELETE | `/lists/{list}/items/{item}` | Update quantity / remove |
