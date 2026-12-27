<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Observability;

use App\Http\Dto\PaymentResponse;
use App\Domain\Enum\PaymentStatus;
use App\Domain\Exception\IdempotencyConflictException;
use App\Domain\Exception\PaymentDeclinedException;
use App\Infrastructure\Observability\PaymentTelemetry;
use ArrayObject;
use DateTimeImmutable;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PaymentTelemetryTest extends TestCase
{
    #[Test]
    public function recordsNestedProcessAndPspSpansWithBusinessMetricsOnSuccess(): void
    {
        /** @var ArrayObject<int, ImmutableSpan> $spanStorage */
        $spanStorage = new ArrayObject();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($spanStorage)));

        $counter = $this->createMock(CounterInterface::class);
        $counter->expects(self::once())
            ->method('add')
            ->with(1, [
                'outcome' => 'succeeded',
                'currency' => 'EUR',
                'payment_method' => 'card',
            ]);

        $histogram = $this->createMock(HistogramInterface::class);
        $histogram->expects(self::once())
            ->method('record')
            ->with(
                self::callback(static fn (mixed $v): bool => is_float($v) && $v >= 0.0),
                ['outcome' => 'succeeded'],
            );

        $meter = $this->createMock(MeterInterface::class);
        $meter->expects(self::once())
            ->method('createCounter')
            ->with('gymbilling.payments.total', '{payment}', self::isString())
            ->willReturn($counter);
        $meter->expects(self::once())
            ->method('createHistogram')
            ->with('gymbilling.psp.charge.duration', 'ms', self::isString())
            ->willReturn($histogram);

        $telemetry = new PaymentTelemetry(
            tracer: $tracerProvider->getTracer('test.payment'),
            meter: $meter,
        );

        $expectedResponse = new PaymentResponse(
            id: 101,
            invoiceId: 10,
            clubId: 1,
            paidByUserId: 100,
            amountCents: 4999,
            currency: 'EUR',
            amountFormatted: '49.99 EUR',
            paymentMethod: 'card',
            status: PaymentStatus::Succeeded,
            gatewayReference: 'gw_ref_1',
            idempotencyKey: 'idem-001',
            createdAt: new DateTimeImmutable('2026-12-27T12:00:00Z'),
            idempotentReplay: false,
        );

        $result = $telemetry->tracePaymentProcess(
            clubId: 1,
            invoiceId: 10,
            currency: 'EUR',
            paymentMethod: 'card',
            operation: static function () use ($telemetry, $expectedResponse): PaymentResponse {
                $telemetry->tracePspCharge(
                    clubId: 1,
                    invoiceId: 10,
                    currency: 'EUR',
                    paymentMethod: 'card',
                    operation: static fn (): string => 'gw_ref_1',
                );

                return $expectedResponse;
            },
        );

        self::assertSame($expectedResponse, $result);
        self::assertCount(2, $spanStorage);

        // Child span finishes first, parent span finishes second.
        $pspSpan = $spanStorage[0];
        $processSpan = $spanStorage[1];
        self::assertInstanceOf(ImmutableSpan::class, $pspSpan);
        self::assertInstanceOf(ImmutableSpan::class, $processSpan);

        self::assertSame('psp.charge', $pspSpan->getName());
        self::assertSame(SpanKind::KIND_CLIENT, $pspSpan->getKind());
        self::assertSame($processSpan->getSpanId(), $pspSpan->getParentSpanId());
        self::assertSame('succeeded', $pspSpan->getAttributes()->get('gymbilling.psp.outcome'));

        self::assertSame('payment.process', $processSpan->getName());
        self::assertSame(SpanKind::KIND_INTERNAL, $processSpan->getKind());
        self::assertSame('succeeded', $processSpan->getAttributes()->get('gymbilling.payment.outcome'));
        self::assertSame(StatusCode::STATUS_UNSET, $processSpan->getStatus()->getCode());
    }

    #[Test]
    public function recordsDeclinedAndConflictOutcomesCorrectly(): void
    {
        /** @var ArrayObject<int, ImmutableSpan> $spanStorage */
        $spanStorage = new ArrayObject();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($spanStorage)));

        $recordedOutcomes = [];
        $counter = $this->createStub(CounterInterface::class);
        $counter->method('add')->willReturnCallback(
            static function (int|float $amount, iterable $attributes) use (&$recordedOutcomes): void {
                foreach ($attributes as $key => $value) {
                    if ($key === 'outcome' && is_string($value)) {
                        $recordedOutcomes[] = $value;
                    }
                }
            },
        );

        $histogram = $this->createMock(HistogramInterface::class);
        $histogram->expects(self::once())
            ->method('record')
            ->with(self::isFloat(), ['outcome' => 'declined']);

        $meter = $this->createStub(MeterInterface::class);
        $meter->method('createCounter')->willReturn($counter);
        $meter->method('createHistogram')->willReturn($histogram);

        $telemetry = new PaymentTelemetry(
            tracer: $tracerProvider->getTracer('test.payment'),
            meter: $meter,
        );

        try {
            $telemetry->tracePaymentProcess(1, 10, 'EUR', 'card_declined', static function () use ($telemetry): never {
                $telemetry->tracePspCharge(1, 10, 'EUR', 'card_declined', static function (): never {
                    throw new PaymentDeclinedException('Declined');
                });
                self::fail('Expected PaymentDeclinedException from tracePspCharge.');
            });
            self::fail('Expected PaymentDeclinedException.');
        } catch (PaymentDeclinedException) {
        }

        try {
            $telemetry->tracePaymentProcess(1, 10, 'EUR', 'ideal', static function (): never {
                throw new IdempotencyConflictException('idem-1');
            });
            self::fail('Expected IdempotencyConflictException.');
        } catch (IdempotencyConflictException) {
        }

        self::assertSame(['declined', 'conflict'], $recordedOutcomes);
        self::assertCount(3, $spanStorage);

        $pspDeclinedSpan = $spanStorage[0];
        $processDeclinedSpan = $spanStorage[1];
        $conflictSpan = $spanStorage[2];
        self::assertInstanceOf(ImmutableSpan::class, $pspDeclinedSpan);
        self::assertInstanceOf(ImmutableSpan::class, $processDeclinedSpan);
        self::assertInstanceOf(ImmutableSpan::class, $conflictSpan);

        // 502 PSP decline sets ERROR status on both psp.charge and payment.process.
        self::assertSame(StatusCode::STATUS_ERROR, $pspDeclinedSpan->getStatus()->getCode());
        self::assertSame(StatusCode::STATUS_ERROR, $processDeclinedSpan->getStatus()->getCode());

        // 409 idempotency conflict records the exception event without setting server ERROR status.
        self::assertSame(StatusCode::STATUS_UNSET, $conflictSpan->getStatus()->getCode());
    }
}
