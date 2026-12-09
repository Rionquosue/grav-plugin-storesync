<?php

declare(strict_types=1);

namespace Grav\Plugin\Storesync;

use Grav\Plugin\Api\Controllers\AbstractApiController;
use Grav\Plugin\Api\Response\ApiResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ReferralAnalyticsController extends AbstractApiController
{
    public function collect(ServerRequestInterface $request): ResponseInterface
    {
        $analytics = new ReferralAnalytics($this->grav);
        if (!$analytics->enabled() || !$analytics->available()) {
            return $this->response(['message' => 'Analytics is unavailable.'], 404);
        }
        if ($request->getHeaderLine('X-StoreSync-Event') !== '1'
            || $request->getHeaderLine('Sec-Fetch-Site') !== 'same-origin') {
            return $this->response(['message' => 'Same-origin event required.'], 403);
        }
        if (!$analytics->allow(\Grav\Common\Uri::ip())) {
            return $this->response(['message' => 'Too many events.'], 429);
        }
        $event = $request->getAttribute('json_body');
        if (!is_array($event) || !$analytics->record($event)) {
            return $this->response(['message' => 'Invalid analytics event.'], 400);
        }
        return $this->response(['recorded' => true]);
    }

    public function export(ServerRequestInterface $request): ResponseInterface
    {
        $analytics = new ReferralAnalytics($this->grav);
        if (!$analytics->enabled() || !$analytics->available()) {
            return $this->response(['message' => 'Analytics is unavailable.'], 404);
        }
        if (!preg_match('/^Bearer (\S+)$/iD', $request->getHeaderLine('Authorization'), $matches)
            || !$analytics->acceptsKey($matches[1])) {
            return $this->response(['message' => 'A valid SignalCraft key is required.'], 401);
        }
        return $this->response($analytics->report($this->days($request)));
    }

    public function dashboard(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.config.read');
        $analytics = new ReferralAnalytics($this->grav);
        if (!$analytics->enabled() || !$analytics->available()) {
            return $this->response(['message' => 'Analytics is unavailable.'], 404);
        }
        return $this->response($analytics->report($this->days($request)));
    }

    public function rotate(ServerRequestInterface $request): ResponseInterface
    {
        $this->requirePermission($request, 'api.config.write');
        $analytics = new ReferralAnalytics($this->grav);
        if (!$analytics->enabled() || !$analytics->available()) {
            return $this->response(['message' => 'Analytics is unavailable.'], 404);
        }
        return $this->response(['key' => $analytics->rotateKey()]);
    }

    private function days(ServerRequestInterface $request): int
    {
        $value = $request->getQueryParams()['days'] ?? 30;
        return is_numeric($value) ? max(1, min(90, (int) $value)) : 30;
    }

    private function response(array $data, int $status = 200): ResponseInterface
    {
        return ApiResponse::create($data, $status, ['Cache-Control' => 'no-store']);
    }
}
