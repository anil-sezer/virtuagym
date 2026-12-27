<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use Throwable;

final class AuthenticationFailedException extends ApiException
{
    public function __construct(
        string $message = 'Invalid email or password.',
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            statusCode: 401,
            errorCode: 'INVALID_CREDENTIALS',
            previous: $previous,
        );
    }
}
