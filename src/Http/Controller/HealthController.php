<?php

declare(strict_types=1);

namespace App\Http\Controller;

use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Public Kubernetes liveness/readiness probes and non-leaking health summary.
 *
 * Served under the stateless `health` firewall (security: false) so orchestration
 * probes never depend on JWT issuance or user authentication.
 */
#[AsController]
final readonly class HealthController
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Kubernetes liveness probe: confirms the PHP/HTTP process is alive without
     * hitting PostgreSQL, preventing cascading CrashLoopBackOff during DB blips.
     */
    #[Route('/health/live', name: 'health_live', methods: ['GET'])]
    public function live(): JsonResponse
    {
        return new JsonResponse(['status' => 'ok'], Response::HTTP_OK);
    }

    /**
     * Kubernetes readiness probe: verifies live PostgreSQL connectivity so traffic
     * is only routed to pods that can execute transactions.
     */
    #[Route('/health/ready', name: 'health_ready', methods: ['GET'])]
    public function ready(): JsonResponse
    {
        $db = $this->checkDatabase();

        return new JsonResponse(
            data: [
                'status' => $db['healthy'] ? 'ok' : 'unhealthy',
                'checks' => [
                    'database' => $db['check'],
                ],
            ],
            status: $db['healthy'] ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
        );
    }

    /**
     * Non-leaking overall health summary (never exposes DSNs, hostnames, or SQL errors).
     *
     * Includes server local/UTC timestamps to quickly spot NTP clock drift or container
     * timezone misconfiguration (critical for JWT exp/nbf validation and payment timestamps).
     * Todo: Isolate this to the company vpn ip range or a static allowlist to avoid exposing internal service health to the public internet.
     */
    #[Route('/health', name: 'health_summary', methods: ['GET'])]
    public function summary(): JsonResponse
    {
        $db = $this->checkDatabase();
        $localNow = $this->clock->now();
        $utcNow = $localNow->setTimezone(new DateTimeZone('UTC'));

        return new JsonResponse(
            data: [
                'status' => $db['healthy'] ? 'ok' : 'degraded',
                'service' => 'gymbilling-payment-api',
                'time' => [
                    'local' => $localNow->format(DateTimeInterface::ATOM),
                    'utc' => $utcNow->format(DateTimeInterface::ATOM),
                    'timezone' => $localNow->getTimezone()->getName(),
                ],
                'checks' => [
                    'database' => $db['check'],
                ],
            ],
            status: $db['healthy'] ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
        );
    }

    /**
     * @return array{healthy: bool, check: array{status: string, latency_ms?: float}}
     */
    private function checkDatabase(): array
    {
        $startedAt = hrtime(true);

        try {
            $this->connection->fetchOne('SELECT 1');
            $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

            return [
                'healthy' => true,
                'check' => [
                    'status' => 'up',
                    'latency_ms' => $latencyMs,
                ],
            ];
        } catch (Throwable $exception) {
            // Intentional catch at the probe boundary: log details internally,
            // return a clean 503 without leaking database credentials or error messages.
            $this->logger->error('Database readiness check failed.', [
                'event' => 'health.database_unavailable',
                'exception' => $exception,
            ]);

            return [
                'healthy' => false,
                'check' => [
                    'status' => 'down',
                ],
            ];
        }
    }
}
