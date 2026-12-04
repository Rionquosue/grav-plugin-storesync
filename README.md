# Store Sync Plugin

The **Store Sync** plugin for [Grav CMS](https://github.com/getgrav/grav) keeps each product's price, sales count and release date from [Jinxxy](https://jinxxy.com) and [itch.io](https://itch.io), so the theme can show prices and sort products by price, popularity and release date. The [Wingspread](https://github.com/Rionquosue/grav-theme-wingspread) theme uses it on its products page.

## Installation

Download the zip of this repository, unzip it under `user/plugins`, and rename the folder to `storesync`.

## Configuration

Set the keys in the plugin settings, or in `user/config/plugins/storesync.yaml`:

```yaml
enabled: true
jinxxy_api_key: '' # Jinxxy Creator API key with the products_read and orders_read scopes
itch_api_key: ''   # itch.io API key
schedule: '@hourly'
price_mode: highest  # highest, lowest, manual or source
price_source: jinxxy # jinxxy or itch, for price_mode source
```

* **jinxxy_api_key:** create it in the Jinxxy dashboard with the `products_read` and `orders_read` scopes. Empty skips Jinxxy.
* **itch_api_key:** create it on the API keys page of your itch.io account. Empty skips itch.io.
* **schedule:** when the Grav scheduler job `storesync` refreshes the data. The Grav scheduler must be running.
* **price_mode:** which price a product shows:
  1. `highest`: the highest of its store prices.
  2. `lowest`: the lowest of its store prices.
  3. `manual`: the product page's own `price`.
  4. `source`: the price from the store in `price_source`.
* **price_source:** `jinxxy` or `itch`, used by `price_mode: source`.

To refresh straight away:

```bash
bin/grav scheduler -r storesync
```

## Product pages

Give each product page's storefront links (`stores`) the IDs of its store listings, and optionally its own price mode. A link whose URL is on jinxxy.com gives the Jinxxy product ID, and a link on itch.io gives the itch.io game ID:

```yaml
stores:
  - { store: Jinxxy, url: 'https://jinxxy.com/creator/red-shoes', product_id: 'abc123' }
  - { store: itch.io, url: 'https://creator.itch.io/red-shoes', product_id: '1234567' }
price_mode: source   # optional; overrides the plugin setting
price_source: itch   # optional; overrides the plugin setting
price: 12            # used by price_mode manual
```

A product page reads its details in Twig with `storesync.product(page)`:

* **price** and **price_formatted:** chosen by the page's `price_mode`, or the plugin's when the page has none. A page with no store ID always uses its own `price` header (and `currency`, default `USD`). With `source`, a store that has no price for the product gives `null`.
* **sales:** Jinxxy and itch.io sales added together.
* **released:** the earliest store release date, as a Unix timestamp.

Values a store has not reported yet are `null`.

## Where the numbers come from

* **Jinxxy** ([Creator API](https://api.creators.jinxxy.com/v1/docs)): each product's `base_price`, `currency_code` and `created_at`. Jinxxy has no sales count, so the plugin reads the orders and counts each paid order's `DIGITAL_PRODUCT` items per product (fees and discounts are not counted). Orders already counted are remembered in the cache, so later runs read only new orders. Requests are spaced to stay under Jinxxy's 120 requests a minute, so the first run on a store with many orders takes a while.
* **itch.io** ([server-side API](https://itch.io/docs/api/serverside)): each game's `min_price` (in cents, taken as USD), `purchases_count` and `published_at`, from `profile/games`.

The data is cached in `user/data/storesync/stores.json`. A failed refresh is logged and keeps the last data.

## Licence

MIT, see `LICENSE`.
