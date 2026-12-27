<?php

declare(strict_types=1);

namespace App\Http\Dto;

use App\Domain\Enum\InvoiceStatus;
use App\Domain\Entity\Invoice;
use DateTimeImmutable;
use LogicException;

/**
 * Explicit response contract for GET /api/invoices/{invoiceId}.
 *
 * Serialized to snake_case JSON via Symfony Serializer ($this->json())
 * so raw Doctrine entities and user credentials can never leak.
 */
final readonly class InvoiceResponse
{
    public function __construct(
        public int $id,
        public int $clubId,
        public int $memberId,
        public int $amountCents,
        public string $amountFormatted,
        public string $currency,
        public string $description,
        public InvoiceStatus $status,
        public DateTimeImmutable $dueAt,
        public ?DateTimeImmutable $paidAt,
        public DateTimeImmutable $createdAt,
    ) {
    }

    public static function fromEntity(Invoice $invoice): self
    {
        if ($invoice->id === null || $invoice->club->id === null || $invoice->member->id === null) {
            throw new LogicException('Cannot build InvoiceResponse for an unpersisted invoice, club, or member.');
        }

        return new self(
            id: $invoice->id,
            clubId: $invoice->club->id,
            memberId: $invoice->member->id,
            amountCents: $invoice->amountCents,
            amountFormatted: $invoice->amount()->format(),
            currency: $invoice->currency,
            description: $invoice->description,
            status: $invoice->status,
            dueAt: $invoice->dueAt,
            paidAt: $invoice->paidAt,
            createdAt: $invoice->createdAt,
        );
    }
}
