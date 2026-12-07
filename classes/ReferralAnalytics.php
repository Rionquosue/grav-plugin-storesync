<?php

declare(strict_types=1);

namespace Grav\Plugin\Storesync;

use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use PDO;
use RuntimeException;

final class ReferralAnalytics
{
    private const string GUMROAD_DESTINATION = "lower(substr(destination, 1, instr(destination, '/') - 1))
        IN ('gumroad.com', 'gum.co') OR lower(substr(destination, 1, instr(destination, '/') - 1)) LIKE '%.gumroad.com'";

    private ?PDO $database = null;

    public function __construct(private readonly Grav $grav)
    {
    }

    public function enabled(): bool
    {
        return (bool) $this->grav['config']->get('plugins.storesync.signalcraft_api', false);
    }

    public function available(): bool
    {
        return extension_loaded('pdo_sqlite');
    }

    public function rotateKey(): string
    {
        $key = 'sc_' . bin2hex(random_bytes(32));
        $this->database()->prepare("INSERT INTO settings VALUES ('key_hash', :hash)
            ON CONFLICT(name) DO UPDATE SET value = excluded.value")->execute(['hash' => hash('sha256', $key)]);

        return $key;
    }

    public function hasKey(): bool
    {
        return $this->database()->query("SELECT 1 FROM settings WHERE name = 'key_hash'")->fetchColumn() !== false;
    }

    public function acceptsKey(string $key): bool
    {
        if (!preg_match('/^sc_[0-9a-f]{64}$/D', $key)) {
            return false;
        }
        $hash = $this->database()->query("SELECT value FROM settings WHERE name = 'key_hash'")->fetchColumn();

        return is_string($hash) && hash_equals($hash, hash('sha256', $key));
    }

    /** Collect only the source label and the external host/path, without query strings or visitor IDs. */
    public function record(array $event): bool
    {
        $referral = $event['referral'] ?? null;
        if (!is_string($referral) || !preg_match('/^[a-z0-9._-]{1,100}$/D', $referral)) {
            return false;
        }
        $day = gmdate('Y-m-d');
        if (($event['type'] ?? null) === 'view') {
            return $this->database()->prepare('INSERT INTO views VALUES (?, ?, 1)
                ON CONFLICT(day, referral) DO UPDATE SET total = total + 1')->execute([$day, $referral]);
        }

        $id = $event['id'] ?? null;
        $destination = $event['destination'] ?? null;
        if (($event['type'] ?? null) !== 'click' || !is_string($id) || !preg_match('/^[0-9a-f]{32}$/D', $id)
            || !is_string($destination) || strlen($destination) > 500
            || !preg_match('~^[a-z0-9.\-]+(?::[0-9]+)?/[^?#\x00-\x20]*$~iD', $destination)) {
            return false;
        }

        return $this->database()->prepare('INSERT OR IGNORE INTO clicks VALUES (?, ?, ?, ?)')
            ->execute([$id, $day, $referral, $destination]);
    }

    /** Match provider transactions to click IDs without storing purchaser information. */
    public function gumroadSales(array $sales): void
    {
        $database = $this->database();
        $gumroad = self::GUMROAD_DESTINATION;
        $sale = $database->prepare("INSERT INTO sales (id, click_id, amount, currency, active)
            SELECT :id, id, :amount, :currency, :active FROM clicks
            WHERE id = :click_id AND ({$gumroad})
            ON CONFLICT(id) DO UPDATE SET amount = excluded.amount, currency = excluded.currency, active = excluded.active");
        $database->beginTransaction();
        try {
            foreach ($sales as $row) {
                $sale->execute($row);
            }
            $database->commit();
        } catch (\Throwable $error) {
            $database->rollBack();
            throw $error;
        }
    }

    public function finishGumroadSync(): void
    {
        $this->database()->prepare("INSERT INTO settings VALUES ('gumroad_synced_at', :timestamp)
            ON CONFLICT(name) DO UPDATE SET value = excluded.value")->execute(['timestamp' => gmdate('c')]);
    }

    /** Return daily totals. Conversion uses click-date cohorts, even when purchases arrive later. */
    public function report(int $days): array
    {
        $from = gmdate('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $gumroad = self::GUMROAD_DESTINATION;
        $db = $this->database();
        $db->beginTransaction();
        try {
            $views = $db->prepare('SELECT day, referral, total AS page_views FROM views WHERE day >= ? ORDER BY day, referral');
            $views->execute([$from]);
            $clicks = $db->prepare("SELECT day, referral, destination, COUNT(*) AS clicks,
                SUM(CASE WHEN {$gumroad} THEN 1 ELSE 0 END) AS trackable_clicks,
                SUM(EXISTS(SELECT 1 FROM sales WHERE click_id = clicks.id AND active = 1)) AS converted_clicks
                FROM clicks WHERE day >= ? GROUP BY day, referral, destination ORDER BY day, referral, destination");
            $clicks->execute([$from]);
            $sales = $db->prepare('SELECT day, referral, destination, currency, COUNT(*) AS sales,
                SUM(amount) AS gross_minor FROM sales JOIN clicks ON clicks.id = sales.click_id
                WHERE day >= ? AND active = 1 GROUP BY day, referral, destination, currency
                ORDER BY day, referral, destination, currency');
            $sales->execute([$from]);
            $synced = $db->query("SELECT value FROM settings WHERE name = 'gumroad_synced_at'")->fetchColumn();
            $gumroadConfigured = trim((string) $this->grav['config']->get('plugins.storesync.gumroad_access_token', '')) !== '';
            $result = ['from' => $from, 'through' => gmdate('Y-m-d'), 'storefront_conversion' => ['gumroad'],
                'gumroad_configured' => $gumroadConfigured, 'gumroad_synced_at' => $synced ?: null,
                'views' => $views->fetchAll(), 'links' => $clicks->fetchAll(), 'sales' => $sales->fetchAll()];
            $db->commit();

            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function database(): PDO
    {
        if ($this->database !== null) {
            return $this->database;
        }
        if (!$this->available()) {
            throw new RuntimeException('Store Sync analytics requires PDO SQLite.');
        }
        $directory = $this->grav['locator']->findResource('user-data://', true, true) . '/storesync-analytics';
        Folder::create($directory);
        $db = new PDO('sqlite:' . $directory . '/analytics.sqlite', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA busy_timeout = 3000');
        if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 0) {
            $db->exec('CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS views (day TEXT NOT NULL, referral TEXT NOT NULL, total INTEGER NOT NULL, PRIMARY KEY (day, referral));
                CREATE TABLE IF NOT EXISTS clicks (id TEXT PRIMARY KEY, day TEXT NOT NULL, referral TEXT NOT NULL, destination TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS sales (id TEXT PRIMARY KEY, click_id TEXT NOT NULL, amount INTEGER NOT NULL, currency TEXT NOT NULL, active INTEGER NOT NULL);
                CREATE INDEX IF NOT EXISTS clicks_day ON clicks(day);
                CREATE INDEX IF NOT EXISTS sales_click ON sales(click_id, active);
                PRAGMA user_version = 1');
        }
        return $this->database = $db;
    }
}
