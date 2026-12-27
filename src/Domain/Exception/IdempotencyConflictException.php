<?php

declare(strict_types=1);

namespace App\Domain\Exception;

final class IdempotencyConflictException extends ApiException
{
    public function __construct(string $idempotencyKey)
    {
        parent::__construct(
            message: 'Idempotency key was already used with different payment parameters.',
            statusCode: 409,
            errorCode: 'IDEMPOTENCY_KEY_CONFLICT',
            details: ['idempotency_key' => $idempotencyKey],
        );
    }
}
