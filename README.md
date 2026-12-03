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
```

* **jinxxy_api_key:** create it in the Jinxxy dashboard with the `products_read` and `orders_read` scopes. Empty skips Jinxxy.
* **itch_api_key:** create it on the API keys page of your itch.io account. Empty skips itch.io.
* **schedule:** when the Grav scheduler job `storesync` refreshes the data. The Grav scheduler must be running.

To refresh straight away:

```bash
bin/grav scheduler -r storesync
```

## Product pages

Give each product page the IDs of its store listings:

```yaml
jinxxy_id: 'abc123'
itch_id: '1234567'
```

A product page reads its details in Twig with `storesync.product(page)`:

* **price** and **price_formatted:** the highest of its store prices. A page with no store ID uses its own `price` header (and `currency`, default `USD`).
* **sales:** Jinxxy and itch.io sales added together.
* **released:** the earliest store release date, as a Unix timestamp.

Values a store has not reported yet are `null`.

## Where the numbers come from

* **Jinxxy** ([Creator API](https://api.creators.jinxxy.com/v1/docs)): each product's `base_price`, `currency_code` and `created_at`. Jinxxy has no sales count, so the plugin reads the orders and counts each paid order's items per product. Orders already counted are remembered in the cache, so later runs read only new orders. Requests are spaced to stay under Jinxxy's 120 requests a minute, so the first run on a store with many orders takes a while.
* **itch.io** ([server-side API](https://itch.io/docs/api/serverside)): each game's `min_price` (in cents, taken as USD), `purchases_count` and `published_at`, from `profile/games`.

The data is cached in `user/data/storesync/stores.json`. A failed refresh is logged and keeps the last data.

## Licence

MIT, see `LICENSE`.
