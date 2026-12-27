<?php

declare(strict_types=1);

namespace App\Http\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Validated request payload for POST /api/invoices/{invoiceId}/payments.
 *
 * JSON snake_case keys (amount_cents, payment_method, idempotency_key) are mapped
 * automatically by Symfony Serializer's camel_case_to_snake_case name converter.
 */
final readonly class PayInvoiceRequest
{
    /**
     * Supported payment methods for the billing demo.
     * "card_declined" deterministically triggers a gateway decline in SimulatedPaymentGateway
     * so rollback and 502 error handling can be verified end-to-end.
     *
     * @var list<string>
     */
    public const array ALLOWED_PAYMENT_METHODS = [
        'card',
        'sepa_debit',
        'ideal',
        'card_declined',
    ];

    // Upper bound matching PostgreSQL 32-bit INT column (amount_cents) to fail early at validation
    private const int MAX_AMOUNT_CENTS = 2_147_483_647;

    public function __construct(
        #[Assert\Positive(message: 'Amount in minor units must be a positive integer.')]
        #[Assert\LessThanOrEqual(
            value: self::MAX_AMOUNT_CENTS,
            message: 'Amount exceeds maximum supported minor units.',
        )]
        public int $amountCents = 0,

        #[Assert\NotBlank(message: 'Currency is required.')]
        #[Assert\Regex(
            pattern: '/^[A-Za-z]{3}\z/',
            message: 'Currency must be a 3-letter ISO-4217 code.',
        )]
        public string $currency = '',

        #[Assert\NotBlank(message: 'Payment method is required.')]
        #[Assert\Choice(
            choices: self::ALLOWED_PAYMENT_METHODS,
            message: 'Unsupported payment method. Allowed values: {{ choices }}.',
        )]
        public string $paymentMethod = '',

        #[Assert\NotBlank(message: 'Idempotency key is required.')]
        #[Assert\Length(
            min: 8,
            max: 128,
            minMessage: 'Idempotency key must be at least {{ limit }} characters.',
            maxMessage: 'Idempotency key cannot exceed {{ limit }} characters.',
        )]
        #[Assert\Regex(
            pattern: '/^[A-Za-z0-9._:-]+\z/',
            message: 'Idempotency key may only contain letters, digits, dots, underscores, colons, and hyphens.',
        )]
        public string $idempotencyKey = '',
    ) {
    }
}
