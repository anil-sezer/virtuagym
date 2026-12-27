<?php

declare(strict_types=1);

namespace App\Domain\Exception;

final class PaymentValidationException extends ApiException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(string $message, array $details = [])
    {
        parent::__construct(
            message: $message,
            statusCode: 422,
            errorCode: 'PAYMENT_VALIDATION_FAILED',
            details: $details,
        );
    }
}
