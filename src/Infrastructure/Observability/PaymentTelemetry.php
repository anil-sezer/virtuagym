<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use App\Http\Dto\PaymentResponse;
use App\Domain\Exception\ApiException;
use App\Domain\Exception\IdempotencyConflictException;
use App\Domain\Exception\InvoiceAlreadyPaidException;
use App\Domain\Exception\PaymentDeclinedException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use Throwable;

/**
 * Encapsulates OpenTelemetry spans and business metrics for the payment flow so
 * ProcessPaymentHandler stays focused on domain/transactional orchestration.
 */
final class PaymentTelemetry
{
    private const string INSTRUMENTATION_SCOPE = 'gymbilling.payment';

    private ?CounterInterface $paymentsTotal = null;
    private ?HistogramInterface $pspChargeDurationMs = null;

    public function __construct(
        private readonly ?TracerInterface $tracer = null,
        private readonly ?MeterInterface $meter = null,
    ) {
    }

    /**
     * @param callable(): PaymentResponse $operation
     */
    public function tracePaymentProcess(
        int $clubId,
        int $invoiceId,
        string $currency,
        string $paymentMethod,
        callable $operation,
    ): PaymentResponse {
        $span = $this->tracer()
            ->spanBuilder('payment.process')
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttribute('gymbilling.club_id', $clubId)
            ->setAttribute('gymbilling.invoice_id', $invoiceId)
            ->setAttribute('gymbilling.currency', $currency)
            ->setAttribute('gymbilling.payment_method', $paymentMethod)
            ->startSpan();

        $scope = $span->activate();

        try {
            $response = $operation();
            $outcome = $response->idempotentReplay ? 'idempotent_replay' : 'succeeded';

            $span->setAttribute('gymbilling.payment.outcome', $outcome);
            $this->recordPaymentOutcome($outcome, $currency, $paymentMethod);

            return $response;
        } catch (Throwable $exception) {
            $span->recordException($exception);

            $outcome = $this->classifyFailureOutcome($exception);
            if ($outcome !== null) {
                $span->setAttribute('gymbilling.payment.outcome', $outcome);
                $this->recordPaymentOutcome($outcome, $currency, $paymentMethod);
            }

            if ($this->isServerFailure($exception)) {
                $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
            }

            throw $exception;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    /**
     * @param callable(): string $operation
     */
    public function tracePspCharge(
        int $clubId,
        int $invoiceId,
        string $currency,
        string $paymentMethod,
        callable $operation,
    ): string {
        $span = $this->tracer()
            ->spanBuilder('psp.charge')
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('gymbilling.club_id', $clubId)
            ->setAttribute('gymbilling.invoice_id', $invoiceId)
            ->setAttribute('gymbilling.currency', $currency)
            ->setAttribute('gymbilling.payment_method', $paymentMethod)
            ->startSpan();

        $scope = $span->activate();
        $startedAt = hrtime(true);

        try {
            $gatewayReference = $operation();
            $span->setAttribute('gymbilling.psp.outcome', 'succeeded');
            $this->recordPspDuration($startedAt, 'succeeded');

            return $gatewayReference;
        } catch (Throwable $exception) {
            $outcome = $exception instanceof PaymentDeclinedException ? 'declined' : 'error';

            $span->recordException($exception);
            $span->setAttribute('gymbilling.psp.outcome', $outcome);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
            $this->recordPspDuration($startedAt, $outcome);

            throw $exception;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    private function recordPaymentOutcome(string $outcome, string $currency, string $paymentMethod): void
    {
        $this->paymentsTotal()->add(1, [
            'outcome' => $outcome,
            'currency' => $currency,
            'payment_method' => $paymentMethod,
        ]);
    }

    private function recordPspDuration(int $startedAt, string $outcome): void
    {
        $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 3);
        $this->pspChargeDurationMs()->record($durationMs, [
            'outcome' => $outcome,
        ]);
    }

    private function classifyFailureOutcome(Throwable $exception): ?string
    {
        return match (true) {
            $exception instanceof PaymentDeclinedException => 'declined',
            $exception instanceof IdempotencyConflictException => 'conflict',
            $exception instanceof InvoiceAlreadyPaidException => 'already_paid',
            default => null,
        };
    }

    private function isServerFailure(Throwable $exception): bool
    {
        if ($exception instanceof ApiException) {
            return $exception->statusCode >= 500;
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

    private function paymentsTotal(): CounterInterface
    {
        return $this->paymentsTotal ??= $this->meter()->createCounter(
            name: 'gymbilling.payments.total',
            unit: '{payment}',
            description: 'Total count of invoice payment attempts by outcome.',
        );
    }

    private function pspChargeDurationMs(): HistogramInterface
    {
        return $this->pspChargeDurationMs ??= $this->meter()->createHistogram(
            name: 'gymbilling.psp.charge.duration',
            unit: 'ms',
            description: 'Duration of payment gateway charge calls in milliseconds.',
        );
    }
}
