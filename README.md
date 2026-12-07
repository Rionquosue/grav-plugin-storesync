# Store Sync Plugin

The **Store Sync** plugin for [Grav CMS](https://github.com/getgrav/grav) keeps each product's price, sales count and release date from [Jinxxy](https://jinxxy.com), [itch.io](https://itch.io), [Gumroad](https://gumroad.com), [Lemon Squeezy](https://lemonsqueezy.com) and [Sellfy](https://sellfy.com), so the theme can show prices and sort products by price, popularity and release date. Prices show in each visitor's currency, worked out from their IP address and converted at the European Central Bank's daily rates. The [Wingspread](https://github.com/Rionquosue/grav-theme-wingspread) theme uses it on its products page.

## Installation

Download the zip of this repository, unzip it under `user/plugins`, and rename the folder to `storesync`.

## Configuration

Set the keys in the plugin settings, or in `user/config/plugins/storesync.yaml`:

```yaml
enabled: true
jinxxy_api_key: '' # Jinxxy Creator API key with the products_read and orders_read scopes
itch_api_key: ''   # itch.io API key
gumroad_access_token: '' # Gumroad access token (view_sales scope for sales counts)
lemonsqueezy_api_key: '' # Lemon Squeezy API key
sellfy_store_url: ''     # your Sellfy store's front page, e.g. https://yourstore.sellfy.store
schedule: '@hourly'
convert_prices: true
geo_update_schedule: '@daily'
price_mode: highest  # highest, lowest, manual or source
price_source: jinxxy # jinxxy, itch, gumroad, lemonsqueezy or sellfy, for price_mode source
```

* **jinxxy_api_key:** create it in the Jinxxy dashboard with the `products_read` and `orders_read` scopes. Empty skips Jinxxy.
* **itch_api_key:** create it on the API keys page of your itch.io account. Empty skips itch.io.
* **gumroad_access_token:** on Gumroad, create an application under Settings, Advanced and generate an access token; sales counts need the `view_sales` (or `account`) scope. Empty skips Gumroad.
* **lemonsqueezy_api_key:** create it under Settings, API in Lemon Squeezy. Empty skips Lemon Squeezy. (Lemon Squeezy has said it stops taking new sign-ups and shuts down on 31 March 2027.)
* **sellfy_store_url:** the address of your Sellfy store's front page. Sellfy has no API keys, so the plugin reads prices from the store's public pages. Empty skips Sellfy.
* **schedule:** when the Grav scheduler job `storesync` refreshes the data and exchange rates. However often it runs, the stores are called at most once a clock hour (UTC); a run in an hour they were already called in does nothing. The Grav scheduler must be running.
* **convert_prices:** show prices in each visitor's currency (on by default). See [Currency conversion](#currency-conversion).
* **geo_update_schedule:** when the Grav scheduler job `storesync-geoip` checks for each month's DB-IP Lite database.
* **price_mode:** which price a product shows:
  1. `highest`: the highest of its store prices (prices in different currencies are compared at the exchange rates).
  2. `lowest`: the lowest of its store prices, compared the same way.
  3. `manual`: the product page's own `price`.
  4. `source`: the price from the store in `price_source`.
* **price_source:** `jinxxy`, `itch`, `gumroad`, `lemonsqueezy` or `sellfy`, used by `price_mode: source`.

To refresh straight away, press **Sync now** in the **Store Sync** widget on the Admin2 dashboard (add it from the dashboard's customise menu). It calls the stores and the exchange rates whenever they were last called, downloads the DB-IP Lite database if it isn't there yet, and shows when the stores were last called and what each said. It needs the Configuration API permission (`api.config.read` to see it, `api.config.write` to sync).

## Currency conversion

With **convert_prices** on, each visitor's country comes from the free [DB-IP IP to Country Lite](https://db-ip.com/db/download/ip-to-country-lite) database (CC BY 4.0), the same approach as the After Dark plugin's GeoIP. The database stays on the server, so visitors' addresses aren't sent anywhere. The `storesync-geoip` job downloads it to `user/data/storesync/` and fetches each new month's file; **Sync now** downloads it if it is missing. The database is read with the bundled [MaxMind DB reader](https://github.com/maxmind/MaxMind-DB-Reader-php) (Apache 2.0).

Prices are converted from each store's currency into the currency of the visitor's country at the European Central Bank's reference rates, from [Frankfurter](https://frankfurter.dev), fetched with each sync. The ECB publishes rates for about 30 currencies; a visitor whose currency isn't one of them, whose country isn't known, or who visits before the database and rates are in sees the store's own price. Every price carries its currency's symbol (`NZ$184.39`, `£76.45`, `1,234.50 kr`).

DB-IP's licence asks for a link to DB-IP wherever its results are used. The Wingspread theme shows "IP Geolocation by DB-IP" at the bottom of the products page when prices are converted; another theme needs to show it too.

Behind a proxy or CDN, set Grav's `system.http_x_forwarded` option for the header that carries the visitor's address (for example `cf_connecting_ip` behind Cloudflare), or every visitor looks like the proxy. A CDN that caches the products page would show one visitor's currency to everyone.

## Product pages

Give each product page's storefront links (`stores`) the IDs of its store listings, and optionally its own price mode. A link is a store's when its URL is on the store's domain (jinxxy.com, itch.io, gumroad.com or gum.co, lemonsqueezy.com, sellfy.com or sellfy.store), or its `store` name is the store's name (for a store on its own domain). The first such link with an ID gives the store's ID:

* **Jinxxy:** the product ID. **itch.io:** the game ID.
* **Gumroad:** the product ID or its permalink. A `/l/<permalink>` link needs no `product_id`.
* **Lemon Squeezy:** the product ID or its slug.
* **Sellfy:** the product ID, or none: a `/p/<slug>` link gives it.


```yaml
stores:
  - { store: Jinxxy, url: 'https://jinxxy.com/creator/red-shoes', product_id: 'abc123' }
  - { store: itch.io, url: 'https://creator.itch.io/red-shoes', product_id: '1234567' }
  - { store: Gumroad, url: 'https://creator.gumroad.com/l/red-shoes' }
  - { store: Sellfy, url: 'https://creator.sellfy.store/p/red-shoes/' }
price_mode: source   # optional; overrides the plugin setting
price_source: itch   # optional; overrides the plugin setting
price: 12            # used by price_mode manual
```

A product page reads its details in Twig with `storesync.product(page)`:

* **price**, **currency** and **price_formatted:** chosen by the page's `price_mode`, or the plugin's when the page has none, in the visitor's currency when it could be worked out. A page with no store ID always uses its own `price` header (and `currency`, default `USD`). With `source`, a store that has no price for the product gives `null`.
* **store_price** and **store_currency:** the price before conversion.
* **sales:** the stores' sales added together (Sellfy gives none).
* **released:** the earliest store release date, as a Unix timestamp.

Values a store has not reported yet are `null`.

`storesync.visitorCurrency()` gives the currency prices are shown in for this visitor (`NZD`), or `null` when they aren't converted, and `storesync.ratesDate()` the date of the rates in use.

## Where the numbers come from

* **Jinxxy** ([Creator API](https://api.creators.jinxxy.com/v1/docs)): each product's `base_price`, `currency_code` and `created_at`. Jinxxy has no sales count, so the plugin reads the orders and counts each paid order's `DIGITAL_PRODUCT` items per product (fees and discounts are not counted). Orders already counted are remembered in the cache, so later runs read only new orders. Requests are spaced to stay under Jinxxy's 120 requests a minute, so the first run on a store with many orders takes a while.
* **itch.io** ([server-side API](https://itch.io/docs/api/serverside)): each game's `min_price` (in cents, taken as USD), `purchases_count` and `published_at`, from `profile/games`.
* **Gumroad** ([API](https://gumroad.com/api)): each product's `price` (in cents), `currency` and `sales_count`, from `products`. Gumroad gives no release date.
* **Lemon Squeezy** ([API](https://docs.lemonsqueezy.com/api)): each product's `price` (in cents) and `created_at`, in its store's `currency`. Sales are counted from paid and partly refunded orders by their first item's product; orders already counted are remembered, so later runs read only new ones. Test-mode products and orders are left out.
* **Sellfy** (public pages, no API): the store's front page lists its products, and each product page gives its price and currency in its schema.org Product offer. Sellfy gives no sales counts or release dates there.

* **Exchange rates** ([Frankfurter](https://frankfurter.dev)): the ECB's reference rates of the latest working day.

The data is cached in `user/data/storesync/stores.json`. A failed refresh is logged and keeps the last data.

## Licence

MIT, see `LICENSE`.

## Referral analytics and SignalCraft

On public pages, Store Sync appends a `storesync_ref` query parameter to external HTTP and HTTPS links. Set **Outbound Referral Code** in the plugin settings or leave it blank to use the site's hostname. Existing referral parameters, other query parameters and fragments are preserved. Local links and non-web links, including `mailto:`, keep their original addresses.

Enable **SignalCraft API** in the plugin settings to collect analytics. This requires the Grav API plugin and PHP PDO SQLite. In Admin2, open the **Store Sync** dashboard widget to generate a read-only API key. Copy it when it appears. Rotating the key revokes the previous one, and disabling the toggle turns off both collection and API access.

The widget shows the last 30 days of UTC data. Use **Bars** to compare referrals or destination links by clicks, sales, conversion rate or gross sales in one currency. **Candlesticks** show the first, highest, lowest and last daily conversion rate in each week with tracked clicks. Use **Dark theme** to switch the analytics panel independently of Admin2.

- A referral is the inbound `utm_source`, inbound `storesync_ref`, or referring hostname, in that order. It persists in the browser tab as visitors navigate the site.
- Page views and outbound click counts are first-party observations. Destination labels contain the host and path. The plugin stores no visitor IP, buyer details, or URL query strings as analytics data.
- Gumroad links receive an opaque click ID when activated. The hourly Store Sync job matches it against the Gumroad Sales API's `url_params` over a rolling 14-day purchase window. This window also picks up refunds or chargebacks on recent sales. Results count one converted click even if it led to multiple paid sales. Gross amounts follow the storefront's reported minor units and are grouped by currency. A refunded or charged-back sale is excluded. A partially refunded sale remains a conversion, with its original gross.
- Conversion rates divide clicks with a matched paid sale by trackable Gumroad clicks in the same click-date cohort. Recent clicks can convert later. Direct purchases and sales without a recorded click aren't attributed. Jinxxy supports native referral links, but its Creator API order schema does not document an arbitrary click ID or that referral attribution. itch.io's documented API has no corresponding referral field. Both still appear in outbound click counts.

### Read-only API

Send `GET /api/v1/storesync/analytics?days=30` with `Authorization: Bearer <key>`. Use the site's configured Grav API mount and version if they differ. `days` accepts 1–90. The `data` object includes:

| Field | Contents |
|---|---|
| `from`, `through` | Inclusive UTC dates |
| `storefront_conversion`, `gumroad_configured`, `gumroad_synced_at` | Supported conversion provider and Gumroad import status |
| `views` | `day`, `referral`, `page_views` |
| `links` | `day`, `referral`, `destination`, `clicks`, `trackable_clicks`, `converted_clicks` |
| `sales` | `day`, `referral`, `destination`, `currency`, `sales`, `gross_minor` |

Use authenticated HTTPS for exports from a deployed site. The analytics database lives under Grav's `user-data://storesync-analytics`. Back it up with site data.
