<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use Throwable;

final class PaymentDeclinedException extends ApiException
{
    public function __construct(
        string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            message: sprintf('Payment gateway declined the transaction: %s', $reason),
            statusCode: 502,
            errorCode: 'PAYMENT_GATEWAY_DECLINED',
            previous: $previous,
        );
    }
}
