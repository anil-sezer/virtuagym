<?php

declare(strict_types=1);

namespace App\Infrastructure\Outbox;

use App\Domain\Event\DomainEventInterface;
use App\Domain\Entity\OutboxEvent;
use LogicException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Converts immutable domain events into OutboxEvent entities using Symfony Serializer
 * (camelCase -> snake_case name converter + ISO-8601 DateTimeNormalizer).
 */
final readonly class OutboxEventFactory
{
    public function __construct(
        private NormalizerInterface $normalizer,
    ) {
    }

    public function fromDomainEvent(DomainEventInterface $event): OutboxEvent
    {
        $normalized = $this->normalizer->normalize($event);
        if (!is_array($normalized)) {
            throw new LogicException(sprintf(
                'Expected domain event %s to normalize to an array.',
                $event::class,
            ));
        }

        /** @var array<string, mixed> $payload */
        $payload = $normalized;

        return new OutboxEvent(
            aggregateType: $event->aggregateType(),
            aggregateId: $event->aggregateId(),
            eventType: $event->eventType(),
            payload: $payload,
            createdAt: $event->occurredAt(),
        );
    }
}
