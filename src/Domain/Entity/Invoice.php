<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Domain\Enum\InvoiceStatus;
use App\Domain\ValueObject\Money;
use App\Infrastructure\Persistence\InvoiceRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: InvoiceRepository::class)]
#[ORM\Table(name: 'invoices')]
#[ORM\Index(name: 'idx_invoices_club_member', columns: ['club_id', 'member_id'])]
#[ORM\Index(name: 'idx_invoices_status', columns: ['status'])]
class Invoice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(name: 'club_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    public readonly Club $club;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'member_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    public readonly User $member;

    #[ORM\Column]
    public readonly int $amountCents;

    #[ORM\Column(length: 3)]
    public readonly string $currency;

    #[ORM\Column(length: 255)]
    public readonly string $description;

    #[ORM\Column(length: 20, enumType: InvoiceStatus::class)]
    public private(set) InvoiceStatus $status;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public readonly DateTimeImmutable $dueAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public private(set) ?DateTimeImmutable $paidAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public readonly DateTimeImmutable $createdAt;

    public function __construct(
        Club               $club,
        User               $member,
        int                $amountCents,
        string             $currency,
        string             $description,
        DateTimeImmutable  $dueAt,
        ?DateTimeImmutable $createdAt = null,
    ) {
        if ($member->club !== $club) {
            throw new \InvalidArgumentException('Invoice member must belong to the same club.');
        }
        if ($amountCents <= 0) {
            throw new \InvalidArgumentException('Invoice amount in minor units must be positive.');
        }

        $normalizedCurrency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/', $normalizedCurrency) !== 1) {
            throw new \InvalidArgumentException('Currency must be a 3-letter ISO-4217 code.');
        }

        $trimmedDescription = trim($description);
        if ($trimmedDescription === '') {
            throw new \InvalidArgumentException('Invoice description cannot be empty.');
        }

        $this->club = $club;
        $this->member = $member;
        $this->amountCents = $amountCents;
        $this->currency = $normalizedCurrency;
        $this->description = $trimmedDescription;
        $this->status = InvoiceStatus::Open;
        $this->dueAt = $dueAt;
        $this->createdAt = $createdAt ?? new DateTimeImmutable();
    }

    public function amount(): Money
    {
        return Money::positive($this->amountCents, $this->currency);
    }

    public function isOpen(): bool
    {
        return $this->status === InvoiceStatus::Open;
    }

    public function isPaid(): bool
    {
        return $this->status === InvoiceStatus::Paid;
    }

    public function markPaid(DateTimeImmutable $paidAt): void
    {
        if ($this->status !== InvoiceStatus::Open) {
            throw new \DomainException('Only open invoices can be marked as paid.');
        }

        $this->status = InvoiceStatus::Paid;
        $this->paidAt = $paidAt;
    }
}
