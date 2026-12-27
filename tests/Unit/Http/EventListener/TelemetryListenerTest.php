<?php

declare(strict_types=1);

namespace App\Tests\Unit\Http\EventListener;

use App\Domain\Exception\InvoiceAlreadyPaidException;
use App\Http\EventListener\RequestIdListener;
use App\Http\EventListener\TelemetryListener;
use ArrayObject;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as SpanInMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class TelemetryListenerTest extends TestCase
{
    #[Test]
    public function recordsRootServerSpanParentContextAndRedMetrics(): void
    {
        /** @var ArrayObject<int, ImmutableSpan> $spanStorage */
        $spanStorage = new ArrayObject();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor(new SpanInMemoryExporter($spanStorage)));

        $expectedAttributes = [
            'http.request.method' => 'POST',
            'http.route' => 'api_invoices_pay',
            'http.response.status_code' => 201,
        ];

        $counter = $this->createMock(CounterInterface::class);
        $counter->expects(self::once())
            ->method('add')
            ->with(1, $expectedAttributes);

        $histogram = $this->createMock(HistogramInterface::class);
        $histogram->expects(self::once())
            ->method('record')
            ->with(
                self::callback(static fn (mixed $value): bool => is_float($value) && $value >= 0.0),
                $expectedAttributes,
            );

        $meter = $this->createMock(MeterInterface::class);
        $meter->expects(self::once())
            ->method('createCounter')
            ->with('http.server.requests', '{request}', self::isString())
            ->willReturn($counter);
        $meter->expects(self::once())
            ->method('createHistogram')
            ->with('http.server.request.duration', 'ms', self::isString())
            ->willReturn($histogram);

        $listener = new TelemetryListener(
            tracer: $tracerProvider->getTracer('test.http'),
            meter: $meter,
        );

        $parentTraceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $parentSpanId = '00f067aa0ba902b7';

        $request = Request::create('/api/invoices/42/payments', 'POST');
        $request->headers->set('traceparent', sprintf('00-%s-%s-01', $parentTraceId, $parentSpanId));
        $request->attributes->set(RequestIdListener::ATTRIBUTE_NAME, 'req-trace-test-123');

        $kernel = $this->createStub(HttpKernelInterface::class);

        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        // Active span is installed in ambient OTel context during request handling.
        self::assertTrue(Span::getCurrent()->getContext()->isValid());
        self::assertSame($parentTraceId, Span::getCurrent()->getContext()->getTraceId());

        // Simulate RouterListener resolving the low-cardinality route name.
        $request->attributes->set('_route', 'api_invoices_pay');

        $listener->onKernelResponse(new ResponseEvent(
            $kernel,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('', Response::HTTP_CREATED),
        ));
        $listener->onKernelFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        // Scope must be cleanly detached after finish_request.
        self::assertFalse(Span::getCurrent()->getContext()->isValid());

        self::assertCount(1, $spanStorage);
        $span = $spanStorage[0];
        self::assertInstanceOf(ImmutableSpan::class, $span);
        self::assertSame('POST api_invoices_pay', $span->getName());
        self::assertSame(SpanKind::KIND_SERVER, $span->getKind());
        self::assertSame($parentTraceId, $span->getTraceId());
        self::assertSame($parentSpanId, $span->getParentSpanId());
        self::assertSame('POST', $span->getAttributes()->get('http.request.method'));
        self::assertSame('api_invoices_pay', $span->getAttributes()->get('http.route'));
        self::assertSame(201, $span->getAttributes()->get('http.response.status_code'));
        self::assertSame('req-trace-test-123', $span->getAttributes()->get('app.request_id'));
        self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    #[Test]
    public function skipsKubernetesHealthProbes(): void
    {
        /** @var ArrayObject<int, ImmutableSpan> $spanStorage */
        $spanStorage = new ArrayObject();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor(new SpanInMemoryExporter($spanStorage)));
        $listener = new TelemetryListener(tracer: $tracerProvider->getTracer('test.http'));
        $kernel = $this->createStub(HttpKernelInterface::class);

        foreach (['/health/live', '/health/ready'] as $path) {
            $request = Request::create($path, 'GET');
            $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('ok', 200)));
            $listener->onKernelFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        }

        self::assertCount(0, $spanStorage);
    }

    #[Test]
    public function marksSpanErrorOnlyForServerExceptionsNotClient4xx(): void
    {
        /** @var ArrayObject<int, ImmutableSpan> $spanStorage */
        $spanStorage = new ArrayObject();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor(new SpanInMemoryExporter($spanStorage)));
        $listener = new TelemetryListener(tracer: $tracerProvider->getTracer('test.http'));
        $kernel = $this->createStub(HttpKernelInterface::class);

        // 4xx domain conflict should record the exception event without flipping server span status to ERROR.
        $clientErrRequest = Request::create('/api/invoices/1/payments', 'POST');
        $clientErrRequest->attributes->set('_route', 'api_invoices_pay');
        $listener->onKernelRequest(new RequestEvent($kernel, $clientErrRequest, HttpKernelInterface::MAIN_REQUEST));
        $listener->onKernelException(new ExceptionEvent(
            $kernel,
            $clientErrRequest,
            HttpKernelInterface::MAIN_REQUEST,
            new InvoiceAlreadyPaidException(1),
        ));
        $listener->onKernelResponse(new ResponseEvent($kernel, $clientErrRequest, HttpKernelInterface::MAIN_REQUEST, new Response('', 409)));
        $listener->onKernelFinishRequest(new FinishRequestEvent($kernel, $clientErrRequest, HttpKernelInterface::MAIN_REQUEST));

        // 5xx unexpected runtime exception MUST set span status to ERROR.
        $serverErrRequest = Request::create('/api/invoices/1/payments', 'POST');
        $serverErrRequest->attributes->set('_route', 'api_invoices_pay');
        $listener->onKernelRequest(new RequestEvent($kernel, $serverErrRequest, HttpKernelInterface::MAIN_REQUEST));
        $listener->onKernelException(new ExceptionEvent(
            $kernel,
            $serverErrRequest,
            HttpKernelInterface::MAIN_REQUEST,
            new RuntimeException('Database connection lost.'),
        ));
        $listener->onKernelResponse(new ResponseEvent($kernel, $serverErrRequest, HttpKernelInterface::MAIN_REQUEST, new Response('', 500)));
        $listener->onKernelFinishRequest(new FinishRequestEvent($kernel, $serverErrRequest, HttpKernelInterface::MAIN_REQUEST));

        self::assertCount(2, $spanStorage);

        $clientSpan = $spanStorage[0];
        self::assertInstanceOf(ImmutableSpan::class, $clientSpan);
        self::assertSame(StatusCode::STATUS_UNSET, $clientSpan->getStatus()->getCode());
        self::assertCount(1, $clientSpan->getEvents());

        $serverSpan = $spanStorage[1];
        self::assertInstanceOf(ImmutableSpan::class, $serverSpan);
        self::assertSame(StatusCode::STATUS_ERROR, $serverSpan->getStatus()->getCode());
        self::assertCount(1, $serverSpan->getEvents());
    }
}
