<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use RuntimeException;
use Throwable;

/**
 * Base exception for expected domain/application failures mapped to safe HTTP JSON responses.
 */
abstract class ApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $details Safe client-facing metadata (never secrets or stack traces).
     */
    public function __construct(
        string $message,
        public readonly int $statusCode,
        public readonly string $errorCode,
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
