<?php

declare(strict_types=1);

namespace App\Domain\Exception;

final class InvoiceAlreadyPaidException extends ApiException
{
    public function __construct(int $invoiceId)
    {
        parent::__construct(
            message: sprintf('Invoice %d is already paid.', $invoiceId),
            statusCode: 409,
            errorCode: 'INVOICE_ALREADY_PAID',
            details: ['invoice_id' => $invoiceId],
        );
    }
}
