# Store Sync Plugin

The **Store Sync** plugin for [Grav CMS](https://github.com/getgrav/grav) keeps each product's price, sales count and release date from [Jinxxy](https://jinxxy.com) and [itch.io](https://itch.io), so the theme can show prices and sort products by price, popularity and release date. Prices show in each visitor's currency, worked out from their IP address and converted at the European Central Bank's daily rates. The [Wingspread](https://github.com/Rionquosue/grav-theme-wingspread) theme uses it on its products page.

## Installation

Download the zip of this repository, unzip it under `user/plugins`, and rename the folder to `storesync`.

## Configuration

Set the keys in the plugin settings, or in `user/config/plugins/storesync.yaml`:

```yaml
enabled: true
jinxxy_api_key: '' # Jinxxy Creator API key with the products_read and orders_read scopes
itch_api_key: ''   # itch.io API key
schedule: '@hourly'
convert_prices: true
geo_update_schedule: '@daily'
price_mode: highest  # highest, lowest, manual or source
price_source: jinxxy # jinxxy or itch, for price_mode source
```

* **jinxxy_api_key:** create it in the Jinxxy dashboard with the `products_read` and `orders_read` scopes. Empty skips Jinxxy.
* **itch_api_key:** create it on the API keys page of your itch.io account. Empty skips itch.io.
* **schedule:** when the Grav scheduler job `storesync` refreshes the data and exchange rates. However often it runs, the stores are called at most once a clock hour (UTC); a run in an hour they were already called in does nothing. The Grav scheduler must be running.
* **convert_prices:** show prices in each visitor's currency (on by default). See [Currency conversion](#currency-conversion).
* **geo_update_schedule:** when the Grav scheduler job `storesync-geoip` checks for each month's DB-IP Lite database.
* **price_mode:** which price a product shows:
  1. `highest`: the highest of its store prices.
  2. `lowest`: the lowest of its store prices.
  3. `manual`: the product page's own `price`.
  4. `source`: the price from the store in `price_source`.
* **price_source:** `jinxxy` or `itch`, used by `price_mode: source`.

To refresh straight away, press **Sync now** in the **Store Sync** widget on the Admin2 dashboard (add it from the dashboard's customise menu). It calls the stores and the exchange rates whenever they were last called, downloads the DB-IP Lite database if it isn't there yet, and shows when the stores were last called and what each said. It needs the Configuration API permission (`api.config.read` to see it, `api.config.write` to sync).

## Currency conversion

With **convert_prices** on, each visitor's country comes from the free [DB-IP IP to Country Lite](https://db-ip.com/db/download/ip-to-country-lite) database (CC BY 4.0), the same approach as the After Dark plugin's GeoIP. The database stays on the server, so visitors' addresses aren't sent anywhere. The `storesync-geoip` job downloads it to `user/data/storesync/` and fetches each new month's file; **Sync now** downloads it if it is missing. The database is read with the bundled [MaxMind DB reader](https://github.com/maxmind/MaxMind-DB-Reader-php) (Apache 2.0).

Prices are converted from each store's currency into the currency of the visitor's country at the European Central Bank's reference rates, from [Frankfurter](https://frankfurter.dev), fetched with each sync. The ECB publishes rates for about 30 currencies; a visitor whose currency isn't one of them, whose country isn't known, or who visits before the database and rates are in sees the store's own price. Every price carries its currency's symbol (`NZ$184.39`, `£76.45`, `1,234.50 kr`).

DB-IP's licence asks for a link to DB-IP wherever its results are used. The Wingspread theme shows "IP Geolocation by DB-IP" at the bottom of the products page when prices are converted; another theme needs to show it too.

Behind a proxy or CDN, set Grav's `system.http_x_forwarded` option for the header that carries the visitor's address (for example `cf_connecting_ip` behind Cloudflare), or every visitor looks like the proxy. A CDN that caches the products page would show one visitor's currency to everyone.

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

* **price**, **currency** and **price_formatted:** chosen by the page's `price_mode`, or the plugin's when the page has none, in the visitor's currency when it could be worked out. A page with no store ID always uses its own `price` header (and `currency`, default `USD`). With `source`, a store that has no price for the product gives `null`.
* **store_price** and **store_currency:** the price before conversion.
* **sales:** Jinxxy and itch.io sales added together.
* **released:** the earliest store release date, as a Unix timestamp.

Values a store has not reported yet are `null`.

`storesync.visitorCurrency()` gives the currency prices are shown in for this visitor (`NZD`), or `null` when they aren't converted, and `storesync.ratesDate()` the date of the rates in use.

## Where the numbers come from

* **Jinxxy** ([Creator API](https://api.creators.jinxxy.com/v1/docs)): each product's `base_price`, `currency_code` and `created_at`. Jinxxy has no sales count, so the plugin reads the orders and counts each paid order's `DIGITAL_PRODUCT` items per product (fees and discounts are not counted). Orders already counted are remembered in the cache, so later runs read only new orders. Requests are spaced to stay under Jinxxy's 120 requests a minute, so the first run on a store with many orders takes a while.
* **itch.io** ([server-side API](https://itch.io/docs/api/serverside)): each game's `min_price` (in cents, taken as USD), `purchases_count` and `published_at`, from `profile/games`.

* **Exchange rates** ([Frankfurter](https://frankfurter.dev)): the ECB's reference rates of the latest working day.

The data is cached in `user/data/storesync/stores.json`. A failed refresh is logged and keeps the last data.

## Licence

MIT, see `LICENSE`.
