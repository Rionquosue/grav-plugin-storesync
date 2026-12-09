<?php

declare(strict_types=1);

namespace Grav\Plugin;

use Composer\Autoload\ClassLoader;
use Grav\Common\Grav;
use Grav\Common\Plugin;
use Grav\Framework\Psr7\Response;
use Grav\Plugin\Storesync\GeoIp;
use Grav\Plugin\Storesync\ReferralAnalytics;
use Grav\Plugin\Storesync\ReferralAnalyticsController;
use Grav\Plugin\Storesync\StoreSync;
use Grav\Plugin\Storesync\StoreSyncController;
use RocketTheme\Toolbox\Event\Event;

class StoresyncPlugin extends Plugin
{
    public static function getSubscribedEvents(): array
    {
        return [
            // Before the API reads and decodes the request body.
            'onPluginsInitialized' => ['refuseLargeEvents', 100000],
            'onSchedulerInitialized' => ['onSchedulerInitialized', 0],
            'onTwigSiteVariables' => ['onTwigSiteVariables', 0],
            'onApiRegisterRoutes' => ['onApiRegisterRoutes', 0],
            'onApiCollectPublicRoutes' => ['onApiCollectPublicRoutes', 0],
            'onApiDashboardWidgets' => ['onApiDashboardWidgets', 0],
        ];
    }

    /** The largest analytics event body accepted, in bytes; a real event is under 700. */
    private const int MAX_EVENT_BYTES = 1024;

    /**
     * The analytics events address is public, so its body is checked before the API reads or decodes it.
     * The browser script always sends a Content-Length, so a request without one (chunked) is refused
     * (411), and one longer than any real event is refused (413). The server reads no more of the body
     * than Content-Length says.
     */
    public function refuseLargeEvents(): void
    {
        $request = $this->grav['request'];
        if ($request->getMethod() !== 'POST') {
            return;
        }
        $base = '/' . trim((string) $this->config->get('plugins.api.route', '/api'), '/')
            . '/' . trim((string) $this->config->get('plugins.api.version_prefix', 'v1'), '/');
        if ('/' . trim((string) $this->grav['uri']->route(), '/') !== $base . '/storesync/events') {
            return;
        }

        $length = $request->getHeaderLine('Content-Length');
        $status = null;
        if ($length === '' || $request->getHeaderLine('Transfer-Encoding') !== '') {
            $status = 411;
        } elseif (!ctype_digit($length) || strlen($length) > 6 || (int) $length > self::MAX_EVENT_BYTES) {
            $status = 413;
        }
        if ($status !== null) {
            $this->grav->close(new Response($status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
                json_encode(['message' => $status === 411 ? 'Content-Length required.' : 'Event too large.'])));
        }
    }

    public function autoload(): ClassLoader
    {
        $loader = new ClassLoader();
        $loader->addPsr4('Grav\\Plugin\\Storesync\\', __DIR__ . '/classes/');
        // The MaxMind DB reader (Apache 2.0) reads the DB-IP Lite database.
        $loader->addPsr4('MaxMind\\Db\\', __DIR__ . '/vendor/maxmind-db/reader/src/MaxMind/Db/');
        $loader->register();

        return $loader;
    }

    /**
     * Refreshes the Jinxxy and itch.io data on the schedule set in the plugin settings
     * (at most once a clock hour), and keeps the DB-IP Lite database up to date while prices are converted.
     */
    public function onSchedulerInitialized(Event $event): void
    {
        $at = trim((string) $this->config->get('plugins.storesync.schedule', ''));
        if ($at !== '') {
            $job = $event['scheduler']->addFunction(StoreSync::class . '::scheduledSync', [], 'storesync');
            $job->at($at);
            $job->output('log://storesync.out');
            $job->backlink('/plugins/storesync');
        }

        $geoAt = trim((string) $this->config->get('plugins.storesync.geo_update_schedule', ''));
        if ($geoAt !== '' && $this->config->get('plugins.storesync.convert_prices', true)) {
            $job = $event['scheduler']->addFunction(GeoIp::class . '::update', [], 'storesync-geoip');
            $job->at($geoAt);
            $job->output('log://storesync-geoip.out');
            $job->backlink('/plugins/storesync');
        }
    }

    /**
     * Templates read a product's store details with `storesync.product(page)`.
     */
    public function onTwigSiteVariables(): void
    {
        if ($this->isAdmin()) {
            return;
        }
        $this->grav['twig']->twig_vars['storesync'] = new StoreSync(Grav::instance());
        $analytics = new ReferralAnalytics($this->grav);
        $eventUrl = null;
        if ($analytics->enabled() && $analytics->available() && $this->config->get('plugins.api.enabled')) {
            $route = trim((string) $this->config->get('plugins.api.route', '/api'), '/');
            $version = trim((string) $this->config->get('plugins.api.version_prefix', 'v1'), '/');
            $eventUrl = rtrim($this->grav['uri']->rootUrl(), '/') . "/{$route}/{$version}/storesync/events";
        }
        $code = trim((string) $this->config->get('plugins.storesync.referral_code', ''));
        $config = json_encode(['code' => $code, 'collect' => $eventUrl],
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->grav['assets']->addInlineJs("window.StoreSyncReferrals = {$config};");
        $this->grav['assets']->addJs('plugin://storesync/js/referrals.js', ['loading' => 'defer']);
    }

    public function onApiRegisterRoutes(Event $event): void
    {
        $routes = $event['routes'];
        $routes->get('/storesync/status', [StoreSyncController::class, 'status']);
        $routes->post('/storesync/sync', [StoreSyncController::class, 'sync']);
        $routes->post('/storesync/events', [ReferralAnalyticsController::class, 'collect']);
        $routes->get('/storesync/analytics', [ReferralAnalyticsController::class, 'export']);
        $routes->get('/storesync/analytics/dashboard', [ReferralAnalyticsController::class, 'dashboard']);
        $routes->post('/storesync/analytics/key', [ReferralAnalyticsController::class, 'rotate']);
    }

    public function onApiCollectPublicRoutes(Event $event): void
    {
        $exact = $event['exact'];
        $exact[] = 'POST ' . $event['api_base'] . '/storesync/events';
        $exact[] = 'GET ' . $event['api_base'] . '/storesync/analytics';
        $event['exact'] = $exact;
    }

    /**
     * Admin2 dashboard widget: when the stores were last called, what each said, and a Sync now button.
     * It is drawn by admin-next/widgets/storesync.js.
     */
    public function onApiDashboardWidgets(Event $event): void
    {
        $widgets = $event['widgets'];
        $widgets[] = [
            'id' => 'storesync.status',
            'plugin' => 'storesync',
            'label' => 'Store Sync',
            'icon' => 'ShoppingCart',
            'sizes' => ['sm', 'md', 'lg'],
            'defaultSize' => 'sm',
            'authorize' => 'api.config.read',
            'scriptUrl' => '/gpm/plugins/storesync/widget-script',
            'priority' => 10,
        ];
        $event['widgets'] = $widgets;
    }
}
