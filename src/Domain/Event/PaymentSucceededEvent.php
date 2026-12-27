<?php

declare(strict_types=1);

namespace App\Domain\Event;

use App\Domain\Entity\Payment;
use DateTimeImmutable;
use LogicException;

/**
 * Domain event emitted atomically via the transactional outbox when an invoice payment commits.
 */
final readonly class PaymentSucceededEvent implements DomainEventInterface
{
    public const string AGGREGATE_TYPE = 'payment';
    public const string EVENT_TYPE = 'billing.payment.succeeded';

    public function __construct(
        public int $paymentId,
        public int $invoiceId,
        public int $clubId,
        public int $paidByUserId,
        public int $amountCents,
        public string $currency,
        public string $paymentMethod,
        public string $gatewayReference,
        public string $idempotencyKey,
        public DateTimeImmutable $paidAt,
    ) {
    }

    public static function fromPayment(Payment $payment): self
    {
        if (
            $payment->id === null
            || $payment->invoice->id === null
            || $payment->club->id === null
            || $payment->paidBy->id === null
        ) {
            throw new LogicException('Cannot build PaymentSucceededEvent for an unpersisted payment or relation.');
        }

        return new self(
            paymentId:        $payment->id,
            invoiceId:        $payment->invoice->id,
            clubId:           $payment->club->id,
            paidByUserId:     $payment->paidBy->id,
            amountCents:      $payment->amountCents,
            currency:         $payment->currency,
            paymentMethod:    $payment->paymentMethod,
            gatewayReference: $payment->gatewayReference,
            idempotencyKey:   $payment->idempotencyKey,
            paidAt:           $payment->createdAt,
        );
    }

    public function aggregateType(): string
    {
        return self::AGGREGATE_TYPE;
    }

    public function aggregateId(): string
    {
        return (string) $this->paymentId;
    }

    public function eventType(): string
    {
        return self::EVENT_TYPE;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->paidAt;
    }
}
