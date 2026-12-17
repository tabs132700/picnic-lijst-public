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
php artisan serve
```

Open http://127.0.0.1:8000 on that computer. The first visit opens the setup: choose the
PINs, link the Picnic account, and open the app on other devices. (You can also put
`PICNIC_USERNAME`, `PICNIC_PASSWORD` and `APP_PIN` in `.env`.)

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
| `PICNIC_CART_ENABLED` | `false` | Shows the "In Picnic-winkelmand zetten" button, which adds a list to the Picnic cart. It never places an order |

Other values are in `config/picnic.php`: the client id, User-Agent, `x-picnic-agent`,
timeouts and cache lifetimes. They mirror the library and should only change if
Picnic changes them.

## Admin and worker

There are two PINs. Both are stored as a hash; changing one signs out the devices that used it.

| | Admin | Worker |
|---|---|---|
| Search, recipes, deals, favourites, notes | ✓ | ✓ |
| Make and fill lists, put a list in the Picnic cart | ✓ | ✓ |
| Delete lists, remove products from the Picnic cart | ✓ | – |
| Account page, PINs, API keys, setup | ✓ | – |

`APP_PIN` in `.env` is the admin PIN until one is chosen in the app.

## For the office

- **Standard order:** the admin marks one list (Settings tab); the overview puts it in the cart.
- **Requests:** anyone can ask for something, the admin approves. Answers stay visible for 7 days.
- **Budget per order:** set by the admin, compared with the open list and the cart. A warning, not a block.
- **Name, allergies, rest screen:** kept in the browser of each device (`localStorage`).
- **Allergy filter:** `Allergens` reads Picnic's allergen list and ingredients. Only cards in view are
  checked, one product at a time. What the texts do not settle is shown as unknown.
- **Favourites** are compared with today's price, one search per favourite, when they are on screen.
- **Barcodes** are read from a photo in the browser (`public/js/barcode.js`, EAN-13, UPC-A and EAN-8),
  which also works without https. The server looks the number up at Picnic's public barcode address.

## Language and dark mode

The buttons at the top switch between Dutch and English and between light and dark; each
device remembers its choice in the cookies `lang` and `theme`. The texts in the code are
Dutch and double as the key in `lang/en.json`: use `__('Tekst')` in PHP and Blade, and
`tr('Tekst')` or ``tr`Tekst met ${waarde}` `` in JavaScript. `LanguageTest` fails when a
translation is missing. Product names and recipes come from Picnic and stay Dutch.

## API and AI assistants

Make a key on the Account page (shown once, at most 5, 60 requests a minute each) and send
it as `Authorization: Bearer <key>`.

- `GET /api/v1/tools` lists the tools, `POST /api/v1/tools/{name}` runs one with a JSON
  body. Answers are under `result`, errors under `error` (`code`, `message`).
- `POST /mcp` offers the same tools over the Model Context Protocol:

```bash
claude mcp add --transport http bestel-system http://127.0.0.1:8000/mcp --header "Authorization: Bearer <key>"
```

A key can search, fill lists and (with `PICNIC_CART_ENABLED=true`) add to the cart. It can
never place an order. ChatGPT and claude.ai on the web cannot connect: they need a public
https address and an OAuth login, which this app does not have.

## Running without your PC

The app has to run on something that stays on. `Dockerfile` makes that possible on an
always-on computer in the office (a small server, NAS or Raspberry Pi) or at a web host.
Everything to keep is in `/data`.

In the office, with Docker:

```bash
docker build -t bestel-system .
docker run -d --restart unless-stopped -p 8000:80 -v bestel-data:/data \
  -e APP_KEY="base64:..." -e APP_PIN="..." -e PICNIC_CART_ENABLED=true bestel-system
```

Make the `APP_KEY` with `php artisan key:generate --show` and keep it: without it the saved
settings cannot be read. Over plain http the Picnic password can only be typed on the
computer itself, so also pass `PICNIC_USERNAME` and `PICNIC_PASSWORD` here, and log in with
the code on the Account page.

At [Render](https://render.com): make a Blueprint from `render.yaml` and fill in the values
it asks for. Then open the https address and follow the setup. The app is then reachable
from the whole internet, so choose PINs of at least 8 digits. Picnic may refuse logins from
a data centre; only trying shows that.

## How it works

- `App\Services\Picnic\PicnicClient` logs in with `POST /user/login`. The token
  comes from the `x-picnic-auth` response header. It is cached **encrypted** in
  the Laravel cache and sent on every call. When Picnic answers 401 (or an
  `AUTH_ERROR` / `AUTH_INVALID_CRED` body), the client logs in once more and
  retries once. A second failure throws `PicnicAuthException`.
- If Picnic asks for second-factor authentication (2FA), open the
  Account page (or run `php artisan picnic:login`) and enter the code Picnic sends by SMS or
  e-mail. Repeat this when the session expires.
- Search uses `GET /pages/search-page-results?search_term=…`. The response is a
  nested, undocumented UI tree. `PicnicResponseParser` walks it recursively and
  collects every node that has `id`, `name` and `display_price`. It drops
  duplicates and keeps at most 30 results. Results are cached per term for at
  most an hour, and a search needs at least 2 characters.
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
| GET | `/picnic/images/{imageId}` | Image proxy (`throttle:600,1`, stored in `storage/app/private/picnic-images`) |
| GET/POST | `/lists` | List / create shopping lists |
| GET/PATCH/DELETE | `/lists/{list}` | Show / rename / delete |
| GET/POST | `/pin` | PIN page (`APP_PIN`; without a PIN only this computer gets in) |
| GET | `/setup` | First-time setup (admin) |
| GET/POST | `/account…` | Picnic login, PINs and API keys (admin) |
| GET/POST/DELETE | `/favorites` | Favourite products |
| GET/POST | `/api/v1/tools`, `/mcp` | For other apps, with an API key |
| POST | `/lists/{list}/copy` | Copy a list with its items |
| PUT | `/lists/{list}/status` | Mark a list `open`, `done` or `cancelled` (admin) |
| GET | `/picnic/bought` | In the cart or ordered in the last 14 days (admin) |
| GET | `/account/spending` | Spending from the Picnic orders (admin) |
| POST | `/lists/{list}/cart` | Add the list to the Picnic cart (`throttle:6,1`, needs `PICNIC_CART_ENABLED=true`) |
| POST | `/lists/{list}/items` | Add item (increments quantity if already present) |
| PATCH/DELETE | `/lists/{list}/items/{item}` | Update quantity / remove |
