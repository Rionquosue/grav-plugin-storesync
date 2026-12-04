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
 * Caches each product's price, sales count and release date from Jinxxy and itch.io,
 * and merges them for a product page.
 *
 * Jinxxy Creator API: https://api.creators.jinxxy.com/v1/docs (`x-api-key` header, 120 requests a minute).
 * itch.io server-side API: https://itch.io/docs/api/serverside (`Authorization: Bearer` header).
 */
final class StoreSync
{
    private const string JINXXY_API = 'https://api.creators.jinxxy.com/v1';
    private const string ITCH_GAMES = 'https://api.itch.io/profile/games';
    private const string FILE = 'storesync/stores.json';

    /** Seconds between Jinxxy requests, to stay under 120 requests a minute. */
    private const float JINXXY_DELAY = 0.55;

    private const array SYMBOLS = ['USD' => '$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥', 'CAD' => 'CA$', 'AUD' => 'A$'];

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    public function __construct(private readonly Grav $grav)
    {
    }

    /**
     * Scheduler job: refreshes both stores and saves the cache.
     */
    public static function scheduledSync(): string
    {
        return implode("\n", (new self(Grav::instance()))->sync());
    }

    /**
     * @return list<string> One line per store saying what happened.
     */
    public function sync(): array
    {
        $config = $this->grav['config'];
        $data = $this->load();
        $lines = [];

        $jinxxyKey = trim((string) $config->get('plugins.storesync.jinxxy_api_key', ''));
        if ($jinxxyKey === '') {
            $lines[] = 'jinxxy: no API key, skipped';
        } else {
            try {
                $lines[] = $this->syncJinxxy($jinxxyKey, $data);
            } catch (\Throwable $e) {
                $lines[] = 'jinxxy: sync failed, ' . $e->getMessage();
                $this->grav['log']->error('storesync: Jinxxy sync failed: ' . $e->getMessage());
            }
        }

        $itchKey = trim((string) $config->get('plugins.storesync.itch_api_key', ''));
        if ($itchKey === '') {
            $lines[] = 'itch: no API key, skipped';
        } else {
            try {
                $lines[] = $this->syncItch($itchKey, $data);
            } catch (\Throwable $e) {
                $lines[] = 'itch: sync failed, ' . $e->getMessage();
                $this->grav['log']->error('storesync: itch.io sync failed: ' . $e->getMessage());
            }
        }

        $data['synced_at'] = gmdate('c');
        $this->save($data);

        return $lines;
    }

    /**
     * The Jinxxy and itch.io product IDs from a product page's storefront links (`stores`).
     * A link counts as Jinxxy when its URL is on jinxxy.com, and as itch.io when it is on itch.io;
     * the first such link with a `product_id` gives the ID.
     *
     * @param array<string, mixed> $header
     * @return array{jinxxy: string, itch: string}
     */
    private function storeIds(array $header): array
    {
        $ids = ['jinxxy' => '', 'itch' => ''];
        foreach ((array) ($header['stores'] ?? []) as $link) {
            $link = (array) $link;
            $id = trim((string) ($link['product_id'] ?? ''));
            $host = strtolower((string) parse_url(trim((string) ($link['url'] ?? '')), PHP_URL_HOST));
            if ($id === '' || $host === '') {
                continue;
            }
            foreach (['jinxxy' => 'jinxxy.com', 'itch' => 'itch.io'] as $store => $domain) {
                if ($ids[$store] === '' && ($host === $domain || str_ends_with($host, '.' . $domain))) {
                    $ids[$store] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * A product page's store details:
     * - `price`: chosen by the price mode, from the page's `price_mode` or else the plugin's:
     *   `highest` or `lowest` of its store prices, `manual` (the page's own `price`),
     *   or `source` (the price from the store in `price_source`, `jinxxy` or `itch`).
     *   A page with no store ID always uses its own `price`.
     * - `sales`: Jinxxy and itch.io sales added together.
     * - `released`: the earliest store release date, as a Unix timestamp.
     * Values the stores have not reported (yet) are null.
     *
     * @return array{price: ?float, currency: ?string, price_formatted: ?string, sales: ?int, released: ?int}
     */
    public function product(PageInterface $page): array
    {
        $data = $this->load();
        $config = $this->grav['config'];
        $header = (array) $page->header();
        $entries = [];

        $ids = $this->storeIds($header);
        $jinxxyId = $ids['jinxxy'];
        if ($jinxxyId !== '' && isset($data['jinxxy']['products'][$jinxxyId])) {
            $entries['jinxxy'] = $data['jinxxy']['products'][$jinxxyId] + ['sales' => $data['jinxxy']['sales'][$jinxxyId] ?? 0];
        }
        $itchId = $ids['itch'];
        if ($itchId !== '' && isset($data['itch']['products'][$itchId])) {
            $entries['itch'] = $data['itch']['products'][$itchId];
        }

        $mode = (string) (($header['price_mode'] ?? '') ?: $config->get('plugins.storesync.price_mode', 'highest'));
        $source = (string) (($header['price_source'] ?? '') ?: $config->get('plugins.storesync.price_source', 'jinxxy'));
        if ($jinxxyId === '' && $itchId === '') {
            $mode = 'manual';
        }

        $price = null;
        $currency = null;
        $sales = null;
        $released = null;
        foreach ($entries as $name => $entry) {
            if (isset($entry['price']) && match ($mode) {
                'highest' => $price === null || $entry['price'] > $price,
                'lowest' => $price === null || $entry['price'] < $price,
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

        return [
            'price' => $price,
            'currency' => $currency,
            'price_formatted' => $price === null ? null : self::format($price, $currency ?? 'USD'),
            'sales' => $sales,
            'released' => $released,
        ];
    }

    public static function format(float $price, string $currency): string
    {
        $currency = strtoupper($currency);
        $amount = number_format($price, $currency === 'JPY' ? 0 : 2);

        return isset(self::SYMBOLS[$currency]) ? self::SYMBOLS[$currency] . $amount : "{$amount} {$currency}";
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
