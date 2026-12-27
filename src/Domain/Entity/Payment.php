<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Domain\Enum\PaymentStatus;
use App\Domain\ValueObject\Money;
use App\Infrastructure\Persistence\PaymentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;

#[ORM\Entity(repositoryClass: PaymentRepository::class)]
#[ORM\Table(name: 'payments')]
#[ORM\UniqueConstraint(
    name: 'uniq_payments_club_idempotency',
    columns: ['club_id', 'idempotency_key'],
)]
#[ORM\UniqueConstraint(
    name: 'uniq_payments_succeeded_invoice',
    columns: ['invoice_id'],
    // Matches PostgreSQL's canonical pg_get_expr() predicate for VARCHAR columns so doctrine:schema:validate stays clean
    options: ['where' => "((status)::text = 'SUCCEEDED'::text)"],
)]
#[ORM\Index(name: 'idx_payments_invoice_id', columns: ['invoice_id'])]
class Payment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(name: 'club_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    public readonly Club $club;

    #[ORM\ManyToOne(targetEntity: Invoice::class)]
    #[ORM\JoinColumn(name: 'invoice_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    public readonly Invoice $invoice;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'paid_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    public readonly User $paidBy;

    #[ORM\Column(length: 128)]
    public readonly string $idempotencyKey;

    #[ORM\Column]
    public readonly int $amountCents;

    #[ORM\Column(length: 3)]
    public readonly string $currency;

    #[ORM\Column(length: 32)]
    public readonly string $paymentMethod;

    #[ORM\Column(length: 20, enumType: PaymentStatus::class)]
    public readonly PaymentStatus $status;

    #[ORM\Column(length: 128)]
    public readonly string $gatewayReference;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public readonly \DateTimeImmutable $createdAt;

    public function __construct(
        Club $club,
        Invoice $invoice,
        User $paidBy,
        string $idempotencyKey,
        int $amountCents,
        string $currency,
        string $paymentMethod,
        PaymentStatus $status,
        string $gatewayReference,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        if ($invoice->club !== $club) {
            throw new InvalidArgumentException('Payment invoice must belong to the same club.');
        }
        if ($paidBy->club !== $club) {
            throw new InvalidArgumentException('Payment actor must belong to the same club.');
        }

        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '') {
            throw new InvalidArgumentException('Idempotency key cannot be empty.');
        }
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Payment amount in minor units must be positive.');
        }

        $normalizedCurrency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/', $normalizedCurrency) !== 1) {
            throw new InvalidArgumentException('Currency must be a 3-letter ISO-4217 code.');
        }

        $normalizedMethod = strtolower(trim($paymentMethod));
        if ($normalizedMethod === '') {
            throw new InvalidArgumentException('Payment method cannot be empty.');
        }

        $trimmedGatewayRef = trim($gatewayReference);
        if ($trimmedGatewayRef === '') {
            throw new InvalidArgumentException('Gateway reference cannot be empty.');
        }

        $this->club = $club;
        $this->invoice = $invoice;
        $this->paidBy = $paidBy;
        $this->idempotencyKey = $trimmedKey;
        $this->amountCents = $amountCents;
        $this->currency = $normalizedCurrency;
        $this->paymentMethod = $normalizedMethod;
        $this->status = $status;
        $this->gatewayReference = $trimmedGatewayRef;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
    }

    public function amount(): Money
    {
        return Money::positive($this->amountCents, $this->currency);
    }

    public function matchesRequest(int $invoiceId, Money $amount, string $paymentMethod): bool
    {
        return $this->invoice->id === $invoiceId
            && $this->amount()->equals($amount)
            && $this->paymentMethod === $paymentMethod;
    }
}
