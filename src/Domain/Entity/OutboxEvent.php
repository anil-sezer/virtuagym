<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;

#[ORM\Entity]
#[ORM\Table(name: 'outbox_events')]
#[ORM\Index(
    name: 'idx_outbox_events_unpublished',
    columns: ['created_at'],
    options: ['where' => '(published_at IS NULL)'],
)]
class OutboxEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 64)]
    public readonly string $aggregateType;

    #[ORM\Column(length: 64)]
    public readonly string $aggregateId;

    #[ORM\Column(length: 128)]
    public readonly string $eventType;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    public readonly array $payload;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public readonly DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public private(set) ?DateTimeImmutable $publishedAt = null;

    /** @param array<string, mixed> $payload */
    public function __construct(
        string             $aggregateType,
        string             $aggregateId,
        string             $eventType,
        array              $payload,
        ?DateTimeImmutable $createdAt = null,
    ) {
        $trimmedAggregateType = trim($aggregateType);
        $trimmedAggregateId = trim($aggregateId);
        $trimmedEventType = trim($eventType);

        if ($trimmedAggregateType === '' || $trimmedAggregateId === '' || $trimmedEventType === '') {
            throw new InvalidArgumentException('Outbox aggregate type, aggregate ID, and event type cannot be empty.');
        }

        $this->aggregateType = $trimmedAggregateType;
        $this->aggregateId = $trimmedAggregateId;
        $this->eventType = $trimmedEventType;
        $this->payload = $payload;
        $this->createdAt = $createdAt ?? new DateTimeImmutable();
    }

    public function markPublished(DateTimeImmutable $publishedAt): void
    {
        $this->publishedAt = $publishedAt;
    }
}
