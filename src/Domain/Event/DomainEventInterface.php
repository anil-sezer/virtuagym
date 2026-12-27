<?php

declare(strict_types=1);

namespace App\Domain\Event;

use DateTimeImmutable;

/**
 * Contract for immutable domain events persisted through the transactional outbox.
 */
interface DomainEventInterface
{
    /** @return non-empty-string */
    public function aggregateType(): string;

    /** @return non-empty-string */
    public function aggregateId(): string;

    /** @return non-empty-string */
    public function eventType(): string;

    public function occurredAt(): DateTimeImmutable;
}
