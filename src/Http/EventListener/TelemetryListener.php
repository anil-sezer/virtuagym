<?php

declare(strict_types=1);

namespace App\Http\EventListener;

use App\Domain\Exception\ApiException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\ScopeInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Emits an HTTP server root span (with W3C traceparent extraction) and low-cardinality
 * HTTP RED metrics (rate, errors, duration) for each incoming API request.
 */
final class TelemetryListener
{
    private const string INSTRUMENTATION_SCOPE = 'gymbilling.http';
    private const string ATTR_SPAN = '_telemetry.span';
    private const string ATTR_SCOPE = '_telemetry.scope';
    private const string ATTR_STARTED_AT = '_telemetry.started_at';

    /** @var list<string> */
    private const array IGNORED_PATHS = [
        '/health/live',
        '/health/ready',
    ];

    private ?HistogramInterface $requestDurationMs = null;
    private ?CounterInterface $requestCounter = null;

    public function __construct(
        private readonly ?TracerInterface $tracer = null,
        private readonly ?MeterInterface $meter = null,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: ListenerPriority::TELEMETRY_REQUEST)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (in_array($request->getPathInfo(), self::IGNORED_PATHS, true)) {
            return;
        }

        $parentContext = TraceContextPropagator::getInstance()->extract($request->headers->all());
        $method = $request->getMethod();

        $spanBuilder = $this->tracer()
            ->spanBuilder($method !== '' ? $method : 'HTTP')
            ->setParent($parentContext)
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute('http.request.method', $method)
            ->setAttribute('url.path', $request->getPathInfo());

        $requestId = $request->attributes->get(RequestIdListener::ATTRIBUTE_NAME);
        if (is_string($requestId) && $requestId !== '') {
            $spanBuilder->setAttribute('app.request_id', $requestId);
        }

        $span = $spanBuilder->startSpan();
        $scope = $span->activate();

        $request->attributes->set(self::ATTR_SPAN, $span);
        $request->attributes->set(self::ATTR_SCOPE, $scope);
        $request->attributes->set(self::ATTR_STARTED_AT, hrtime(true));
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: ListenerPriority::TELEMETRY_EXCEPTION)]
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $span = $this->getSpan($event->getRequest());
        if ($span === null) {
            return;
        }

        $throwable = $event->getThrowable();
        $span->recordException($throwable);

        if ($this->isServerError($throwable)) {
            $span->setStatus(StatusCode::STATUS_ERROR, $throwable->getMessage());
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: ListenerPriority::TELEMETRY_RESPONSE)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $span = $this->getSpan($request);
        if ($span === null) {
            return;
        }

        $method = $request->getMethod();
        $route = $this->resolveRouteName($request);
        $statusCode = $event->getResponse()->getStatusCode();

        $span->updateName(sprintf('%s %s', $method, $route));
        $span->setAttribute('http.route', $route);
        $span->setAttribute('http.response.status_code', $statusCode);

        if ($statusCode >= 500) {
            $span->setStatus(StatusCode::STATUS_ERROR);
        }

        $metricAttributes = [
            'http.request.method' => $method,
            'http.route' => $route,
            'http.response.status_code' => $statusCode,
        ];

        $this->requestCounter()->add(1, $metricAttributes);

        $startedAt = $request->attributes->get(self::ATTR_STARTED_AT);
        if (is_int($startedAt)) {
            $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 3);
            $this->requestDurationMs()->record($durationMs, $metricAttributes);
        }
    }

    #[AsEventListener(event: KernelEvents::FINISH_REQUEST, priority: ListenerPriority::TELEMETRY_FINISH)]
    public function onKernelFinishRequest(FinishRequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $scope = $request->attributes->get(self::ATTR_SCOPE);
        if ($scope instanceof ScopeInterface) {
            $scope->detach();
            $request->attributes->remove(self::ATTR_SCOPE);
        }

        $span = $this->getSpan($request);
        if ($span !== null) {
            $span->end();
            $request->attributes->remove(self::ATTR_SPAN);
        }

        $request->attributes->remove(self::ATTR_STARTED_AT);
    }

    private function getSpan(Request $request): ?SpanInterface
    {
        $span = $request->attributes->get(self::ATTR_SPAN);

        return $span instanceof SpanInterface ? $span : null;
    }

    private function resolveRouteName(Request $request): string
    {
        $route = $request->attributes->get('_route');

        return is_string($route) && $route !== '' ? $route : 'unmatched';
    }

    private function isServerError(Throwable $throwable): bool
    {
        if ($throwable instanceof ApiException) {
            return $throwable->statusCode >= 500;
        }

        if ($throwable instanceof HttpExceptionInterface) {
            return $throwable->getStatusCode() >= 500;
        }

        return true;
    }

    private function tracer(): TracerInterface
    {
        return $this->tracer ?? Globals::tracerProvider()->getTracer(self::INSTRUMENTATION_SCOPE);
    }

    private function meter(): MeterInterface
    {
        return $this->meter ?? Globals::meterProvider()->getMeter(self::INSTRUMENTATION_SCOPE);
    }

    private function requestDurationMs(): HistogramInterface
    {
        return $this->requestDurationMs ??= $this->meter()->createHistogram(
            name: 'http.server.request.duration',
            unit: 'ms',
            description: 'Duration of inbound HTTP server requests in milliseconds.',
        );
    }

    private function requestCounter(): CounterInterface
    {
        return $this->requestCounter ??= $this->meter()->createCounter(
            name: 'http.server.requests',
            unit: '{request}',
            description: 'Total count of inbound HTTP server requests.',
        );
    }
}
