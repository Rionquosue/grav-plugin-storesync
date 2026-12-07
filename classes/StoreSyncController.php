<?php

declare(strict_types=1);

namespace Grav\Plugin\Storesync;

use Grav\Plugin\Api\Controllers\AbstractApiController;
use Grav\Plugin\Api\Response\ApiResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * API routes behind the Admin2 dashboard widget.
 */
final class StoreSyncController extends AbstractApiController
{
    /** GET /storesync/status: when the stores were last called and what each said. */
    public function status(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.config.read');

        return ApiResponse::create($this->widgetStatus());
    }

    /**
     * POST /storesync/sync: calls the stores and the exchange rates now, whenever they were last called.
     * Also downloads the DB-IP Lite database if prices are converted and it isn't there yet.
     */
    public function sync(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.config.write');
        @set_time_limit(0);

        $sync = new StoreSync($this->grav);
        $lines = $sync->sync(true);
        if ($this->grav['config']->get('plugins.storesync.convert_prices', true) && GeoIp::installedRelease() === null) {
            try {
                $lines[] = 'geoip: ' . GeoIp::update();
            } catch (\Throwable $e) {
                $lines[] = 'geoip: download failed, ' . $e->getMessage();
            }
        }

        return ApiResponse::create(['message' => implode('; ', $lines)] + $this->widgetStatus());
    }

    private function widgetStatus(): array
    {
        $analytics = new ReferralAnalytics($this->grav);
        return (new StoreSync($this->grav))->status() + [
            'signalcraft_api' => $analytics->enabled(),
            'analytics_available' => $analytics->available(),
            'analytics_key_configured' => $analytics->enabled() && $analytics->available() && $analytics->hasKey(),
        ];
    }
}
