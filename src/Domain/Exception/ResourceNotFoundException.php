<?php

declare(strict_types=1);

namespace App\Domain\Exception;

final class ResourceNotFoundException extends ApiException
{
    public function __construct(string $message, string $errorCode = 'RESOURCE_NOT_FOUND')
    {
        parent::__construct(
            message: $message,
            statusCode: 404,
            errorCode: $errorCode,
        );
    }

    public static function invoice(int $invoiceId): self
    {
        return new self(
            message: sprintf('Invoice %d was not found.', $invoiceId),
            errorCode: 'INVOICE_NOT_FOUND',
        );
    }
}
