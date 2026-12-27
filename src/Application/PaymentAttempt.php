<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\ValueObject\Money;
use App\Domain\Entity\User;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Immutable parameter object describing a single invoice payment attempt.
 *
 * Built once at the use-case boundary (ProcessPaymentHandler::handle()) from the validated
 * PayInvoiceRequest, then passed through each transactional step instead of drilling primitives.
 */
#[Exclude]
final readonly class PaymentAttempt
{
    public function __construct(
        public User $actor,
        public Money $amount,
        public string $paymentMethod,
        public string $idempotencyKey,
        public DateTimeImmutable $requestedAt,
    ) {
    }
}
