<?php

namespace App\Controller;

use App\Monitor\Heartbeat;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Dead-man switch endpoint (agents-brain-community#394): 200 while the monitor cycle ran recently, 503 when it did not.
 * Public like /monitor/run; it only carries the timestamp and the age of the last cycle.
 */
final class MonitorHeartbeatController
{
    #[Route('/monitor/heartbeat', name: 'monitor_heartbeat', methods: ['GET'])]
    public function __invoke(Heartbeat $heartbeat): JsonResponse
    {
        $status = $heartbeat->status(time());
        $response = new JsonResponse($status, $status['ok'] ? 200 : 503);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
