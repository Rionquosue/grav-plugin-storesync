<?php

declare(strict_types=1);

namespace Grav\Plugin\Storesync;

use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use Grav\Common\HTTP\Client;
use InvalidArgumentException;
use MaxMind\Db\Reader;
use RuntimeException;

/**
 * Looks visitors' countries up in the DB-IP IP to Country Lite database, and keeps that database up to date.
 * The same approach as the After Dark plugin, with the smaller country database.
 *
 * The database is published monthly under CC BY 4.0: https://db-ip.com/db/download/ip-to-country-lite
 * Pages that show a result from it must link to DB-IP ("IP Geolocation by DB-IP").
 */
final class GeoIp
{
    private const string DOWNLOAD_URL = 'https://download.db-ip.com/free/dbip-country-lite-%s.mmdb.gz';
    private const string DATABASE_TYPE = 'DBIP-Country-Lite';
    private const string FILE = 'storesync/dbip-country-lite.mmdb';

    /**
     * The address's country ISO code (`NZ`), or null when the database has no country for it
     * or hasn't been downloaded yet.
     */
    public static function country(string $ip): ?string
    {
        $path = self::databasePath();
        if (!is_file($path)) {
            return null;
        }

        $reader = new Reader($path);
        try {
            $record = $reader->get($ip);
        } catch (InvalidArgumentException) {
            $record = null;
        } finally {
            $reader->close();
        }

        $country = \is_array($record) ? strtoupper((string) ($record['country']['iso_code'] ?? '')) : '';

        return $country === '' ? null : $country;
    }

    /** The month of the installed database (`2026-12`), or null when none is installed. */
    public static function installedRelease(): ?string
    {
        $meta = self::databasePath() . '.json';
        if (!is_file(self::databasePath()) || !is_file($meta)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($meta), true);

        return \is_array($data) && isset($data['release']) ? (string) $data['release'] : null;
    }

    /**
     * Scheduler job: downloads this month's database once DB-IP has published it.
     * Until then, a site with no database gets last month's.
     */
    public static function update(): string
    {
        $path = self::databasePath();
        $installed = self::installedRelease();
        $months = [gmdate('Y-m'), gmdate('Y-m', strtotime('first day of last month'))];

        foreach ($months as $month) {
            if ($installed !== null && strcmp($month, $installed) <= 0) {
                return "DB-IP Lite {$installed} is up to date";
            }
            if (self::download($month, $path)) {
                return "Downloaded DB-IP Lite {$month}";
            }
        }

        if ($installed !== null) {
            return "DB-IP Lite {$months[0]} is not published yet; keeping {$installed}";
        }

        throw new RuntimeException('No DB-IP Lite release found for ' . implode(' or ', $months));
    }

    private static function databasePath(): string
    {
        return Grav::instance()['locator']->findResource('user-data://', true, true) . '/' . self::FILE;
    }

    /**
     * Streams the month's file to disk, unpacks it, checks it opens as the expected database,
     * then puts it in place. Returns false when DB-IP has no file for that month.
     */
    private static function download(string $month, string $path): bool
    {
        Folder::create(\dirname($path));
        $gz = $path . '.download.gz';
        $unpacked = $path . '.download';

        try {
            $client = Client::getClient();
            $response = $client->request('GET', sprintf(self::DOWNLOAD_URL, $month));
            $status = $response->getStatusCode();
            if ($status === 404) {
                return false;
            }
            if ($status !== 200) {
                throw new RuntimeException("DB-IP download for {$month} returned HTTP {$status}");
            }

            $out = fopen($gz, 'wb');
            foreach ($client->stream($response) as $chunk) {
                fwrite($out, $chunk->getContent());
            }
            fclose($out);

            $in = gzopen($gz, 'rb');
            $out = fopen($unpacked, 'wb');
            while (!gzeof($in)) {
                fwrite($out, (string) gzread($in, 1048576));
            }
            gzclose($in);
            fclose($out);

            $reader = new Reader($unpacked);
            $type = $reader->metadata()->databaseType;
            $reader->close();
            if ($type !== self::DATABASE_TYPE) {
                throw new RuntimeException("DB-IP download for {$month} is a {$type} database, not " . self::DATABASE_TYPE);
            }

            rename($unpacked, $path);
            file_put_contents($path . '.json', json_encode(['release' => $month]));
        } finally {
            @unlink($gz);
            @unlink($unpacked);
        }

        return true;
    }
}
