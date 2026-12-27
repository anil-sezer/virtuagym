<?php

declare(strict_types=1);

namespace App\Infrastructure\Gateway;

use App\Domain\Exception\PaymentDeclinedException;
use App\Domain\Gateway\PaymentGatewayInterface;
use App\Domain\ValueObject\Money;

/**
 * Deterministic PSP adapter for local development, live walkthroughs, and integration tests.
 *
 * Declines deterministically when paymentMethod is "card_declined" (matching
 * PayInvoiceRequest::ALLOWED_PAYMENT_METHODS) so rollback and 502 handling are verifiable.
 */
final readonly class SimulatedPaymentGateway implements PaymentGatewayInterface
{
    public const string DECLINED_PAYMENT_METHOD = 'card_declined';

    public function charge(
        int $clubId,
        int $invoiceId,
        Money $amount,
        string $paymentMethod,
        string $idempotencyKey,
    ): string {
        $normalizedMethod = strtolower(trim($paymentMethod));
        if ($normalizedMethod === self::DECLINED_PAYMENT_METHOD) {
            throw new PaymentDeclinedException('Card was declined by the simulated payment gateway.');
        }

        $fingerprint = hash('sha256', sprintf(
            '%d:%d:%d:%s:%s:%s',
            $clubId,
            $invoiceId,
            $amount->amountCents,
            $amount->currency,
            $normalizedMethod,
            trim($idempotencyKey),
        ));

        return 'sim_' . substr($fingerprint, 0, 24);
    }
}
