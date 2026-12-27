<?php

declare(strict_types=1);

namespace App\Http\Dto;

use App\Domain\Enum\PaymentStatus;
use App\Domain\Entity\Payment;
use DateTimeImmutable;
use LogicException;

/**
 * Explicit response contract for POST /api/invoices/{invoiceId}/payments.
 *
 * Serialized to snake_case JSON via Symfony Serializer ($this->json()).
 */
final readonly class PaymentResponse
{
    public function __construct(
        public int $id,
        public int $invoiceId,
        public int $clubId,
        public int $paidByUserId,
        public int $amountCents,
        public string $amountFormatted,
        public string $currency,
        public string $paymentMethod,
        public PaymentStatus $status,
        public string $gatewayReference,
        public string $idempotencyKey,
        public bool $idempotentReplay,
        public DateTimeImmutable $createdAt,
    ) {
    }

    public static function fromEntity(Payment $payment, bool $idempotentReplay = false): self
    {
        if (
            $payment->id === null
            || $payment->invoice->id === null
            || $payment->club->id === null
            || $payment->paidBy->id === null
        ) {
            throw new LogicException('Cannot build PaymentResponse for an unpersisted payment or relation.');
        }

        return new self(
            id: $payment->id,
            invoiceId: $payment->invoice->id,
            clubId: $payment->club->id,
            paidByUserId: $payment->paidBy->id,
            amountCents: $payment->amountCents,
            amountFormatted: $payment->amount()->format(),
            currency: $payment->currency,
            paymentMethod: $payment->paymentMethod,
            status: $payment->status,
            gatewayReference: $payment->gatewayReference,
            idempotencyKey: $payment->idempotencyKey,
            idempotentReplay: $idempotentReplay,
            createdAt: $payment->createdAt,
        );
    }
}
