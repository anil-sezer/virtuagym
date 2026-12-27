<?php

declare(strict_types=1);

namespace App\Domain\Gateway;

use App\Domain\Exception\PaymentDeclinedException;
use App\Domain\ValueObject\Money;

/**
 * Boundary contract (port) for external Payment Service Providers (PSPs).
 *
 * Keeps core billing orchestration independent of vendor-specific SDKs
 * and enables deterministic test doubles without network I/O.
 */
interface PaymentGatewayInterface
{
    /**
     * Charges the requested monetary amount via the configured payment provider.
     *
     * @return non-empty-string Provider-assigned gateway transaction reference.
     *
     * @throws PaymentDeclinedException When the provider declines the charge.
     */
    public function charge(
        int $clubId,
        int $invoiceId,
        Money $amount,
        string $paymentMethod,
        string $idempotencyKey,
    ): string;
}
