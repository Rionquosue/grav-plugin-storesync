<?php

declare(strict_types=1);

namespace Grav\Plugin\Storesync;

use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use Grav\Common\HTTP\Client;
use Grav\Common\Page\Interfaces\PageInterface;
use RuntimeException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Caches each product's price, sales count and release date from Jinxxy, itch.io, Gumroad,
 * Lemon Squeezy and Sellfy,
 * and merges them for a product page, with the price in the visitor's currency.
 *
 * The stores are called at most once a clock hour by the scheduler; the dashboard widget's
 * Sync now button calls them straight away. Exchange rates are fetched with each sync.
 *
 * Jinxxy Creator API: https://api.creators.jinxxy.com/v1/docs (`x-api-key` header, 120 requests a minute).
 * itch.io server-side API: https://itch.io/docs/api/serverside (`Authorization: Bearer` header).
 * Gumroad API v2: https://gumroad.com/api (`access_token`; sales counts need the view_sales or account scope).
 * Lemon Squeezy API: https://docs.lemonsqueezy.com/api (`Authorization: Bearer`, JSON:API).
 * Sellfy has no API keys, so its prices are read from the store's public pages (each product page's
 * schema.org Product offer); Sellfy gives no sales counts or release dates there.
 * Exchange rates: the European Central Bank's daily reference rates, from https://frankfurter.dev (no key).
 */
final class StoreSync
{
    private const string JINXXY_API = 'https://api.creators.jinxxy.com/v1';
    private const string ITCH_GAMES = 'https://api.itch.io/profile/games';
    private const string GUMROAD_API = 'https://api.gumroad.com/v2';
    private const string LEMONSQUEEZY_API = 'https://api.lemonsqueezy.com/v1';

    /**
     * The stores, with the domains their storefront links are on. A link also counts for a store when its
     * Store name is the store's name (for a store on its own domain, such as a Sellfy custom domain).
     */
    public const array STORES = [
        'jinxxy' => ['name' => 'Jinxxy', 'domains' => ['jinxxy.com']],
        'itch' => ['name' => 'itch.io', 'domains' => ['itch.io']],
        'gumroad' => ['name' => 'Gumroad', 'domains' => ['gumroad.com', 'gum.co']],
        'lemonsqueezy' => ['name' => 'Lemon Squeezy', 'domains' => ['lemonsqueezy.com']],
        'sellfy' => ['name' => 'Sellfy', 'domains' => ['sellfy.com', 'sellfy.store']],
    ];

    /** Currencies whose smallest unit is the whole unit, as stores that count in cents give them. */
    private const array NO_CENTS = ['JPY', 'KRW', 'HUF', 'ISK', 'CLP', 'VND', 'TWD', 'UGX'];

    private const string RATES_URL = 'https://api.frankfurter.dev/v1/latest?base=EUR';
    private const string FILE = 'storesync/stores.json';

    /** Seconds between Jinxxy requests, to stay under 120 requests a minute. */
    private const float JINXXY_DELAY = 0.55;

    /**
     * Symbols of the currencies prices can be converted to (those the ECB publishes rates for).
     * A leading space puts the symbol after the amount (12.50 kr).
     */
    private const array SYMBOLS = [
        'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥', 'CAD' => 'CA$', 'AUD' => 'A$',
        'NZD' => 'NZ$', 'BRL' => 'R$', 'CHF' => 'Fr. ', 'CNY' => 'CN¥', 'CZK' => ' Kč', 'DKK' => ' kr.',
        'HKD' => 'HK$', 'HUF' => ' Ft', 'IDR' => 'Rp', 'ILS' => '₪', 'INR' => '₹', 'ISK' => ' kr',
        'KRW' => '₩', 'MXN' => 'MX$', 'MYR' => 'RM', 'NOK' => ' kr', 'PHP' => '₱', 'PLN' => ' zł',
        'RON' => ' lei', 'SEK' => ' kr', 'SGD' => 'S$', 'THB' => '฿', 'TRY' => '₺', 'ZAR' => 'R',
    ];

    /** Currencies shown without decimals. */
    private const array WHOLE = ['JPY', 'KRW', 'HUF', 'ISK', 'IDR'];

    /** The countries using each currency the ECB publishes rates for, by ISO code. */
    private const array COUNTRIES = [
        'AUD' => 'AU CC CX KI NF NR TV',
        'BRL' => 'BR',
        'CAD' => 'CA',
        'CHF' => 'CH LI',
        'CNY' => 'CN',
        'CZK' => 'CZ',
        'DKK' => 'DK FO GL',
        'EUR' => 'AD AT AX BE BG BL CY DE EA EE ES FI FR GF GP GR HR IC IE IT LT LU LV MC ME MF MQ MT NL PM PT RE SI SK SM VA XK YT',
        'GBP' => 'GB GG IM JE',
        'HKD' => 'HK',
        'HUF' => 'HU',
        'IDR' => 'ID',
        'ILS' => 'IL PS',
        'INR' => 'IN',
        'ISK' => 'IS',
        'JPY' => 'JP',
        'KRW' => 'KR',
        'MXN' => 'MX',
        'MYR' => 'MY',
        'NOK' => 'NO SJ',
        'NZD' => 'CK NU NZ PN TK',
        'PHP' => 'PH',
        'PLN' => 'PL',
        'RON' => 'RO',
        'SEK' => 'SE',
        'SGD' => 'SG',
        'THB' => 'TH',
        'TRY' => 'TR',
        'USD' => 'AS BQ DG EC FM GU IO MH MP PR PW SV TC TL UM US VG VI ZW',
        'ZAR' => 'LS ZA',
    ];

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /** The visitor's currency, looked up once per request; false until then. */
    private string|null|false $visitorCurrency = false;

    public function __construct(private readonly Grav $grav)
    {
    }

    /**
     * Scheduler job: refreshes both stores and the exchange rates, at most once a clock hour
     * however often the schedule runs it.
     */
    public static function scheduledSync(): string
    {
        return implode("\n", (new self(Grav::instance()))->sync(false));
    }

    /**
     * Calls the stores and the exchange rates and saves the cache.
     * Unless forced, it does nothing when they were already called this clock hour.
     *
     * @return list<string> One line per store saying what happened.
     */
    public function sync(bool $force = true): array
    {
        $file = $this->path();
        Folder::create(dirname($file));
        $lock = fopen($file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['A sync is already running'];
        }

        try {
            $this->data = null;
            $data = $this->load();
            $last = isset($data['started_at']) ? (int) $data['started_at'] : null;
            if (!$force && $last !== null && gmdate('Y-m-d H', $last) === gmdate('Y-m-d H')) {
                return ['Skipped: the stores were already called this hour, at ' . gmdate('H:i', $last) . ' UTC'];
            }

            return $this->callStores($data);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * When the stores were last called and what each said, for the dashboard widget.
     *
     * @return array{started_at: ?int, synced_at: ?int, results: list<string>, rates_date: ?string, geoip: ?string, convert: bool}
     */
    public function status(): array
    {
        $data = $this->load();

        return [
            'started_at' => isset($data['started_at']) ? (int) $data['started_at'] : null,
            'synced_at' => isset($data['synced_at']) ? (int) strtotime((string) $data['synced_at']) : null,
            'results' => array_values((array) ($data['results'] ?? [])),
            'rates_date' => $data['rates']['date'] ?? null,
            'geoip' => GeoIp::installedRelease(),
            'convert' => (bool) $this->grav['config']->get('plugins.storesync.convert_prices', true),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function callStores(array $data): array
    {
        $config = $this->grav['config'];
        $data['started_at'] = time();
        $lines = [];

        // Each store's setting (an API key, or Sellfy's store address) and the method that syncs it.
        $stores = [
            'jinxxy' => ['jinxxy_api_key', 'no API key', $this->syncJinxxy(...)],
            'itch' => ['itch_api_key', 'no API key', $this->syncItch(...)],
            'gumroad' => ['gumroad_access_token', 'no access token', $this->syncGumroad(...)],
            'lemonsqueezy' => ['lemonsqueezy_api_key', 'no API key', $this->syncLemonSqueezy(...)],
            'sellfy' => ['sellfy_store_url', 'no store address', $this->syncSellfy(...)],
        ];
        foreach ($stores as $store => [$setting, $missing, $sync]) {
            $value = trim((string) $config->get('plugins.storesync.' . $setting, ''));
            if ($value === '') {
                $lines[] = "{$store}: {$missing}, skipped";
                continue;
            }
            try {
                $lines[] = $sync($value, $data);
            } catch (\Throwable $e) {
                $lines[] = "{$store}: sync failed, " . $e->getMessage();
                $this->grav['log']->error('storesync: ' . self::STORES[$store]['name'] . ' sync failed: ' . $e->getMessage());
            }
        }

        $analytics = new ReferralAnalytics($this->grav);
        $gumroadToken = trim((string) $config->get('plugins.storesync.gumroad_access_token', ''));
        if ($analytics->enabled() && $analytics->available() && $gumroadToken !== '') {
            try {
                $lines[] = $this->syncGumroadReferrals($gumroadToken, $analytics);
            } catch (\Throwable $e) {
                $lines[] = 'gumroad referrals: sync failed, ' . $e->getMessage();
            }
        }

        try {
            $lines[] = $this->syncRates($data);
        } catch (\Throwable $e) {
            $lines[] = 'rates: update failed, keeping the last rates, ' . $e->getMessage();
            $this->grav['log']->error('storesync: exchange rate update failed: ' . $e->getMessage());
        }

        $data['synced_at'] = gmdate('c');
        $data['results'] = $lines;
        $this->save($data);

        return $lines;
    }

    /**
     * The ECB's reference rates, as units of each currency per euro.
     *
     * @param array<string, mixed> $data
     */
    private function syncRates(array &$data): string
    {
        $response = Client::getClient()->request('GET', self::RATES_URL, ['headers' => ['Accept' => 'application/json']]);
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $rates = ['EUR' => 1.0];
        foreach ((array) ($body['rates'] ?? []) as $code => $rate) {
            if (is_numeric($rate) && $rate > 0) {
                $rates[strtoupper((string) $code)] = (float) $rate;
            }
        }
        if (count($rates) < 2) {
            throw new RuntimeException('no rates in the response');
        }
        $data['rates'] = ['date' => (string) ($body['date'] ?? ''), 'per_eur' => $rates];

        return sprintf('rates: %d currencies, ECB rates of %s', count($rates), $data['rates']['date']);
    }

    /**
     * The currency of the visitor's country, from the DB-IP Lite database, when prices can be converted to it.
     * Null when conversion is off, the database or rates aren't there yet, or the country's currency has no ECB rate.
     */
    public function visitorCurrency(): ?string
    {
        if ($this->visitorCurrency !== false) {
            return $this->visitorCurrency;
        }
        $this->visitorCurrency = null;
        if (!$this->grav['config']->get('plugins.storesync.convert_prices', true)) {
            return null;
        }

        try {
            $country = GeoIp::country(\Grav\Common\Uri::ip());
        } catch (\Throwable $e) {
            $this->grav['log']->error('storesync: location lookup failed, prices are not converted: ' . $e->getMessage());
            $country = null;
        }
        if ($country === null) {
            return null;
        }

        $rates = $this->load()['rates']['per_eur'] ?? [];
        foreach (self::COUNTRIES as $currency => $countries) {
            if (in_array($country, explode(' ', $countries), true)) {
                $this->visitorCurrency = isset($rates[$currency]) ? $currency : null;
                break;
            }
        }

        return $this->visitorCurrency;
    }

    /** The date of the exchange rates in use (`2026-12-04`), or null when there are none yet. */
    public function ratesDate(): ?string
    {
        $date = $this->load()['rates']['date'] ?? null;

        return $date ? (string) $date : null;
    }

    /** A price in another currency at the cached rates, or null when either currency has no rate. */
    private function convert(float $price, string $from, string $to, bool $round = true): ?float
    {
        $rates = $this->load()['rates']['per_eur'] ?? [];
        $from = strtoupper($from);
        if (!isset($rates[$from], $rates[$to])) {
            return null;
        }

        $converted = $price / $rates[$from] * $rates[$to];

        return $round ? round($converted, in_array($to, self::WHOLE, true) ? 0 : 2) : $converted;
    }

    /**
     * Each store's product ID from a product page's storefront links (`stores`). A link is a store's when
     * its URL is on one of the store's domains, or its Store name is the store's name; the first such
     * link with an ID gives it. The ID is the link's `product_id`. A Gumroad or Sellfy link without one
     * uses the product's address in its URL (`/l/<permalink>` on Gumroad, `/p/<slug>` on Sellfy).
     *
     * @param array<string, mixed> $header
     * @return array<string, string> Store key => product ID, for the stores the page links to.
     */
    private function storeIds(array $header): array
    {
        $ids = [];
        foreach ((array) ($header['stores'] ?? []) as $link) {
            $link = (array) $link;
            $url = trim((string) ($link['url'] ?? ''));
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $name = self::simplify((string) ($link['store'] ?? ''));
            foreach (self::STORES as $store => $info) {
                if (isset($ids[$store])) {
                    continue;
                }
                $match = $name !== '' && $name === self::simplify($info['name']);
                foreach ($info['domains'] as $domain) {
                    $match = $match || ($host !== '' && ($host === $domain || str_ends_with($host, '.' . $domain)));
                }
                if (!$match) {
                    continue;
                }
                $id = trim((string) ($link['product_id'] ?? ''));
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($id === '' && $store === 'gumroad' && preg_match('#/l/([^/?]+)#', $path, $m)) {
                    $id = $m[1];
                } elseif ($id === '' && $store === 'sellfy' && preg_match('#/p/([^/?]+)#', $path, $m)) {
                    $id = $m[1];
                }
                if ($id !== '') {
                    $ids[$store] = $id;
                }
            }
        }

        return $ids;
    }

    /** A store name without case, spaces or dots, so "Lemon Squeezy", "lemonsqueezy" and "itch.io" / "itchio" match. */
    private static function simplify(string $name): string
    {
        return (string) preg_replace('/[\s.\-_]+/', '', strtolower(trim($name)));
    }

    /**
     * A product page's store details:
     * - `price`: chosen by the price mode, from the page's `price_mode` or else the plugin's:
     *   `highest` or `lowest` of its store prices, `manual` (the page's own `price`),
     *   or `source` (the price from the store in `price_source`: `jinxxy`, `itch`, `gumroad`,
     *   `lemonsqueezy` or `sellfy`). Highest and lowest compare prices in different currencies at the
     *   cached exchange rates. A page with no store ID always uses its own `price`.
     * - `sales`: the stores' sales added together (Sellfy gives none).
     * - `released`: the earliest store release date, as a Unix timestamp.
     * Values the stores have not reported (yet) are null.
     *
     * `price`, `currency` and `price_formatted` are in the visitor's currency when it could be worked out
     * (see visitorCurrency()); `store_price` and `store_currency` are the price before conversion.
     *
     * @return array{price: ?float, currency: ?string, price_formatted: ?string, store_price: ?float, store_currency: ?string, sales: ?int, released: ?int}
     */
    public function product(PageInterface $page): array
    {
        $data = $this->load();
        $config = $this->grav['config'];
        $header = (array) $page->header();
        $entries = [];

        $ids = $this->storeIds($header);
        foreach ($ids as $store => $id) {
            // Products are kept by ID; Gumroad and Lemon Squeezy also by permalink or slug, Sellfy by slug.
            $key = $data[$store]['aliases'][$id] ?? $id;
            if (isset($data[$store]['products'][$key])) {
                $entries[$store] = $data[$store]['products'][$key];
                if (isset($data[$store]['sales'])) {
                    $entries[$store]['sales'] = $data[$store]['sales'][$key] ?? 0;
                }
            }
        }

        $mode = (string) (($header['price_mode'] ?? '') ?: $config->get('plugins.storesync.price_mode', 'highest'));
        $source = (string) (($header['price_source'] ?? '') ?: $config->get('plugins.storesync.price_source', 'jinxxy'));
        if ($ids === []) {
            $mode = 'manual';
        }

        $price = null;
        $currency = null;
        $sales = null;
        $released = null;
        // Highest and lowest compare in euros when both currencies have rates.
        $inEuros = fn (float $amount, ?string $from): float => $this->convert($amount, strtoupper($from ?? 'USD'), 'EUR', false) ?? $amount;
        foreach ($entries as $name => $entry) {
            if (isset($entry['price']) && match ($mode) {
                'highest' => $price === null || $inEuros((float) $entry['price'], $entry['currency'] ?? null) > $inEuros($price, $currency),
                'lowest' => $price === null || $inEuros((float) $entry['price'], $entry['currency'] ?? null) < $inEuros($price, $currency),
                'source' => $name === $source,
                default => false,
            }) {
                $price = (float) $entry['price'];
                $currency = $entry['currency'] ?? null;
            }
            if (isset($entry['sales'])) {
                $sales = ($sales ?? 0) + (int) $entry['sales'];
            }
            $time = isset($entry['released']) ? strtotime((string) $entry['released']) : false;
            if ($time !== false && ($released === null || $time < $released)) {
                $released = $time;
            }
        }

        if ($mode === 'manual' && isset($header['price']) && is_numeric($header['price'])) {
            $price = (float) $header['price'];
            $currency = isset($header['currency']) ? (string) $header['currency'] : 'USD';
        }

        $storePrice = $price;
        $storeCurrency = $currency = strtoupper($currency ?? 'USD');
        $visitor = $this->visitorCurrency();
        if ($price !== null && $visitor !== null && $visitor !== $currency) {
            $converted = $this->convert($price, $currency, $visitor);
            if ($converted !== null) {
                $price = $converted;
                $currency = $visitor;
            }
        }

        return [
            'price' => $price,
            'currency' => $price === null ? null : $currency,
            'price_formatted' => $price === null ? null : self::format($price, $currency),
            'store_price' => $storePrice,
            'store_currency' => $storePrice === null ? null : $storeCurrency,
            'sales' => $sales,
            'released' => $released,
        ];
    }

    public static function format(float $price, string $currency): string
    {
        $currency = strtoupper($currency);
        $amount = number_format($price, in_array($currency, self::WHOLE, true) ? 0 : 2);
        if (isset(self::SYMBOLS[$currency])) {
            $symbol = self::SYMBOLS[$currency];

            return str_starts_with($symbol, ' ') ? $amount . $symbol : $symbol . $amount;
        }

        // Other currencies take their symbol from PHP's intl extension (NZ$, R$, ₩…) so a price always carries one.
        if (class_exists(\NumberFormatter::class)) {
            $formatted = (new \NumberFormatter('en_US', \NumberFormatter::CURRENCY))->formatCurrency($price, $currency);
            if ($formatted !== false) {
                return $formatted;
            }
        }

        return "{$currency} {$amount}";
    }

    /**
     * Prices and release dates of every product, and sales counted from orders.
     * Orders already counted are remembered, so later runs read only new orders.
     *
     * @param array<string, mixed> $data
     */
    private function syncJinxxy(string $key, array &$data): string
    {
        $client = Client::getClient();
        $products = [];
        for ($page = 1, $pages = 1; $page <= $pages; $page++) {
            $list = $this->jinxxy($client, $key, '/products', ['page' => $page, 'limit' => 100]);
            $pages = (int) ($list['page_count'] ?? 1);
            foreach ($list['results'] ?? [] as $item) {
                $product = $this->jinxxy($client, $key, '/products/' . rawurlencode((string) $item['id']));
                $products[(string) $product['id']] = [
                    'price' => isset($product['base_price']) ? (float) $product['base_price'] : null,
                    'currency' => $product['currency_code'] ?? null,
                    'released' => $product['created_at'] ?? null,
                ];
            }
        }

        $counted = $data['jinxxy']['orders'] ?? [];
        $sales = $data['jinxxy']['sales'] ?? [];
        $new = 0;
        for ($page = 1, $pages = 1; $page <= $pages; $page++) {
            $list = $this->jinxxy($client, $key, '/orders', ['page' => $page, 'limit' => 100, 'sort_field' => 'created_at', 'sort_order' => 'desc']);
            $pages = (int) ($list['page_count'] ?? 1);
            foreach ($list['results'] ?? [] as $order) {
                $id = (string) $order['id'];
                if (isset($counted[$id])) {
                    // Newest first: everything from here on was counted by an earlier run.
                    break 2;
                }
                if (empty($order['paid_at'])) {
                    continue;
                }
                $detail = $this->jinxxy($client, $key, '/orders/' . rawurlencode($id));
                foreach ($detail['order_items'] ?? [] as $item) {
                    // Only products are sales; fees and discounts are order items too.
                    $target = (string) ($item['target_id'] ?? '');
                    if ($target !== '' && ($item['target_type'] ?? '') === 'DIGITAL_PRODUCT') {
                        $sales[$target] = ($sales[$target] ?? 0) + 1;
                    }
                }
                $counted[$id] = true;
                $new++;
            }
        }

        $data['jinxxy'] = ['products' => $products, 'sales' => $sales, 'orders' => $counted];

        return sprintf('jinxxy: %d products, %d new paid orders counted', count($products), $new);
    }

    /**
     * Price, sales and release date of every game on the itch.io account.
     *
     * @param array<string, mixed> $data
     */
    private function syncItch(string $key, array &$data): string
    {
        $response = Client::getClient()->request('GET', self::ITCH_GAMES, [
            'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'],
        ]);
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if (isset($body['errors'])) {
            throw new RuntimeException(implode(', ', (array) $body['errors']));
        }

        $products = [];
        foreach ($body['games'] ?? [] as $game) {
            $products[(string) $game['id']] = [
                // itch.io gives the minimum price in cents.
                'price' => isset($game['min_price']) ? $game['min_price'] / 100 : null,
                'currency' => 'USD',
                'sales' => (int) ($game['purchases_count'] ?? 0),
                'released' => $game['published_at'] ?? null,
            ];
        }
        $data['itch'] = ['products' => $products];

        return sprintf('itch: %d games', count($products));
    }

    /**
     * Price, sales count and currency of every product on the Gumroad account. Gumroad gives no release date.
     * Products are kept by ID, with their custom permalink and the permalink in their short URL as aliases.
     *
     * @param array<string, mixed> $data
     */
    private function syncGumroad(string $token, array &$data): string
    {
        $response = Client::getClient()->request('GET', self::GUMROAD_API . '/products', [
            'query' => ['access_token' => $token],
            'headers' => ['Accept' => 'application/json'],
        ]);
        $status = $response->getStatusCode();
        $body = json_decode($response->getContent(false), true);
        if ($status !== 200 || !\is_array($body) || empty($body['success'])) {
            throw new RuntimeException("/products returned HTTP {$status}" . (isset($body['message']) ? ": {$body['message']}" : ''));
        }

        $products = [];
        $aliases = [];
        foreach ($body['products'] ?? [] as $product) {
            if (!empty($product['deleted'])) {
                continue;
            }
            $id = (string) $product['id'];
            $currency = strtoupper((string) ($product['currency'] ?? 'usd'));
            $products[$id] = [
                'price' => isset($product['price']) ? self::fromCents((int) $product['price'], $currency) : null,
                'currency' => $currency,
                'sales' => isset($product['sales_count']) ? (int) $product['sales_count'] : null,
                'released' => null,
            ];
            foreach ([(string) ($product['custom_permalink'] ?? ''), (string) preg_replace('#^.*/l/#', '', (string) ($product['short_url'] ?? ''))] as $alias) {
                if ($alias !== '' && $alias !== (string) ($product['short_url'] ?? '')) {
                    $aliases[$alias] = $id;
                }
            }
        }
        $data['gumroad'] = ['products' => $products, 'aliases' => $aliases];

        return sprintf('gumroad: %d products', count($products));
    }

    /** Refresh recent paid purchases and refund state with the existing hourly store sync. */
    private function syncGumroadReferrals(string $token, ReferralAnalytics $analytics): string
    {
        $client = Client::getClient();
        $query = ['after' => gmdate('Y-m-d', strtotime('-14 days'))];
        $seen = [];
        for ($page = 0; $page < 100; $page++) {
            $response = $client->request('GET', self::GUMROAD_API . '/sales', [
                'auth_bearer' => $token,
                'query' => $query,
                'headers' => ['Accept' => 'application/json'],
            ]);
            $body = json_decode($response->getContent(false), true);
            if ($response->getStatusCode() !== 200 || empty($body['success']) || !is_array($body['sales'] ?? null)) {
                throw new RuntimeException('/sales returned HTTP ' . $response->getStatusCode());
            }
            $sales = [];
            foreach ($body['sales'] as $sale) {
                $click = $sale['url_params']['storesync_click'] ?? null;
                if (!is_string($click) || !preg_match('/^[0-9a-f]{32}$/D', $click) || empty($sale['id'])) {
                    continue;
                }
                $currency = strtoupper((string) ($sale['currency'] ?? ''));
                $sales[] = [
                    'id' => (string) $sale['id'],
                    'click_id' => $click,
                    'amount' => max(0, (int) ($sale['price'] ?? 0)),
                    'currency' => preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : 'UNKNOWN',
                    'active' => (int) (!empty($sale['paid']) && empty($sale['refunded']) && empty($sale['chargedback'])),
                ];
            }
            $analytics->gumroadSales($sales);

            $next = $body['next_page_key'] ?? null;
            if ($next === null && is_string($body['next_page_url'] ?? null)) {
                parse_str((string) parse_url($body['next_page_url'], PHP_URL_QUERY), $nextQuery);
                $next = $nextQuery['page_key'] ?? null;
            }
            if (!is_string($next) || $next === '') {
                $analytics->finishGumroadSync();
                return 'gumroad referrals: recent sales checked';
            }
            if (isset($seen[$next])) {
                throw new RuntimeException('/sales returned a repeated page cursor');
            }
            $seen[$next] = true;
            $query['page_key'] = $next;
        }
        throw new RuntimeException('/sales reached the page limit');
    }

    /**
     * Price, release date and currency of every Lemon Squeezy product, and sales counted from paid orders
     * (each order's first item). Orders already counted are remembered, so later runs read only new ones.
     *
     * @param array<string, mixed> $data
     */
    private function syncLemonSqueezy(string $key, array &$data): string
    {
        $client = Client::getClient();
        $currencies = [];
        foreach ($this->lemonSqueezyPages($client, $key, '/stores') as $store) {
            $currencies[(string) $store['id']] = strtoupper((string) ($store['attributes']['currency'] ?? 'USD'));
        }

        $products = [];
        $aliases = [];
        foreach ($this->lemonSqueezyPages($client, $key, '/products') as $product) {
            $a = $product['attributes'] ?? [];
            if (!empty($a['test_mode'])) {
                continue;
            }
            $id = (string) $product['id'];
            $currency = $currencies[(string) ($a['store_id'] ?? '')] ?? 'USD';
            $products[$id] = [
                'price' => isset($a['price']) ? self::fromCents((int) $a['price'], $currency) : null,
                'currency' => $currency,
                'released' => $a['created_at'] ?? null,
            ];
            if (($a['slug'] ?? '') !== '') {
                $aliases[(string) $a['slug']] = $id;
            }
        }

        $counted = $data['lemonsqueezy']['orders'] ?? [];
        $sales = $data['lemonsqueezy']['sales'] ?? [];
        $new = 0;
        // Newest first: once an order counted by an earlier run turns up, the rest were counted too.
        foreach ($this->lemonSqueezyPages($client, $key, '/orders', stopAt: $counted) as $order) {
            $a = $order['attributes'] ?? [];
            if (($a['status'] ?? '') === 'pending') {
                continue; // not settled yet: looked at again next time
            }
            $counted[(string) $order['id']] = true;
            if (!empty($a['test_mode']) || !\in_array($a['status'] ?? '', ['paid', 'partial_refund'], true)) {
                continue;
            }
            $target = (string) ($a['first_order_item']['product_id'] ?? '');
            if ($target !== '') {
                $sales[$target] = ($sales[$target] ?? 0) + 1;
                $new++;
            }
        }

        $data['lemonsqueezy'] = ['products' => $products, 'aliases' => $aliases, 'sales' => $sales, 'orders' => $counted];

        return sprintf('lemonsqueezy: %d products, %d new paid orders counted', count($products), $new);
    }

    /**
     * Every resource of a Lemon Squeezy list, 100 a page. With $stopAt, stops at the first ID in it.
     *
     * @param array<string, mixed> $stopAt
     * @return \Generator<array<string, mixed>>
     */
    private function lemonSqueezyPages(HttpClientInterface $client, string $key, string $path, array $stopAt = []): \Generator
    {
        for ($page = 1, $last = 1; $page <= $last; $page++) {
            $response = $client->request('GET', self::LEMONSQUEEZY_API . $path, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $key,
                    'Accept' => 'application/vnd.api+json',
                    'Content-Type' => 'application/vnd.api+json',
                ],
                'query' => ['page[number]' => $page, 'page[size]' => 100],
            ]);
            $status = $response->getStatusCode();
            $body = json_decode($response->getContent(false), true);
            if ($status !== 200 || !\is_array($body)) {
                $error = $body['errors'][0]['detail'] ?? $body['errors'][0]['title'] ?? null;
                throw new RuntimeException("{$path} returned HTTP {$status}" . ($error ? ": {$error}" : ''));
            }
            $last = (int) ($body['meta']['page']['lastPage'] ?? 1);
            foreach ($body['data'] ?? [] as $item) {
                if (isset($stopAt[(string) ($item['id'] ?? '')])) {
                    return;
                }
                yield $item;
            }
        }
    }

    /**
     * Price and currency of every product in the Sellfy store, read from its public pages: the store page
     * links each product, and each product page gives its price in its schema.org Product offer.
     * Products are kept by their address (`/p/<slug>`) and their Sellfy product ID.
     *
     * @param array<string, mixed> $data
     */
    private function syncSellfy(string $storeUrl, array &$data): string
    {
        if (!preg_match('#^https?://#i', $storeUrl)) {
            $storeUrl = 'https://' . $storeUrl;
        }
        $client = Client::getClient();
        $html = $client->request('GET', $storeUrl, ['headers' => ['Accept' => 'text/html']])->getContent();
        $host = (string) parse_url($storeUrl, PHP_URL_HOST);

        $pages = [];
        $ids = [];
        if (preg_match_all('#data-product-id="([^"]+)".{0,800}?href="(https?://[^"]+/p/([^/"?]+)/?)"#s', $html, $found, PREG_SET_ORDER)) {
            foreach ($found as [, $id, $url, $slug]) {
                $pages[$slug] = $url;
                $ids[$slug] = $id;
            }
        }
        if (preg_match_all('#href="((?:https?://' . preg_quote($host, '#') . ')?/p/([^/"?]+)/?)"#', $html, $found, PREG_SET_ORDER)) {
            foreach ($found as [, $url, $slug]) {
                $pages[$slug] ??= str_starts_with($url, '/') ? rtrim($storeUrl, '/') . $url : $url;
            }
        }

        $products = [];
        $aliases = [];
        foreach ($pages as $slug => $url) {
            $page = $client->request('GET', $url, ['headers' => ['Accept' => 'text/html']])->getContent();
            $offer = self::schemaOffer($page);
            if ($offer === null) {
                continue;
            }
            $products[$slug] = ['price' => $offer['price'], 'currency' => $offer['currency'], 'released' => null];
            if (isset($ids[$slug])) {
                $aliases[$ids[$slug]] = $slug;
            }
        }
        $data['sellfy'] = ['products' => $products, 'aliases' => $aliases];

        return sprintf('sellfy: %d products', count($products));
    }

    /**
     * The price and currency of a page's schema.org Product offer, or null when it has none.
     *
     * @return array{price: float, currency: string}|null
     */
    private static function schemaOffer(string $html): ?array
    {
        preg_match_all('#<script[^>]*application/ld\+json[^>]*>(.*?)</script>#s', $html, $scripts);
        foreach ($scripts[1] as $json) {
            $items = json_decode(html_entity_decode($json), true);
            foreach (isset($items['@type']) ? [$items] : (array) $items as $item) {
                if (!\is_array($item) || ($item['@type'] ?? '') !== 'Product') {
                    continue;
                }
                $offer = $item['offers'] ?? null;
                $offer = isset($offer[0]) ? $offer[0] : $offer;
                if (\is_array($offer) && isset($offer['price']) && is_numeric($offer['price'])) {
                    return ['price' => (float) $offer['price'], 'currency' => strtoupper((string) ($offer['priceCurrency'] ?? 'USD'))];
                }
            }
        }

        return null;
    }

    /** A price a store gives in the currency's smallest unit (cents), in whole units. */
    private static function fromCents(int $amount, string $currency): float
    {
        return \in_array(strtoupper($currency), self::NO_CENTS, true) ? (float) $amount : $amount / 100;
    }

    /**
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function jinxxy(HttpClientInterface $client, string $key, string $path, array $query = []): array
    {
        usleep((int) (self::JINXXY_DELAY * 1_000_000));
        $response = $client->request('GET', self::JINXXY_API . $path, [
            'headers' => ['x-api-key' => $key, 'Accept' => 'application/json'],
            'query' => $query,
        ]);
        $status = $response->getStatusCode();
        if ($status !== 200) {
            $error = json_decode($response->getContent(false), true);
            throw new RuntimeException("{$path} returned HTTP {$status}" . (isset($error['message']) ? ": {$error['message']}" : ''));
        }

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        if ($this->data === null) {
            $file = $this->path();
            $this->data = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        }

        return $this->data;
    }

    /** @param array<string, mixed> $data */
    private function save(array $data): void
    {
        $file = $this->path();
        Folder::create(dirname($file));
        file_put_contents($file . '.tmp', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        rename($file . '.tmp', $file);
        $this->data = $data;
    }

    private function path(): string
    {
        return $this->grav['locator']->findResource('user-data://', true, true) . '/' . self::FILE;
    }
}
