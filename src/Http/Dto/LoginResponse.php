<?php

declare(strict_types=1);

namespace App\Http\Dto;

use App\Domain\Enum\UserRole;
use App\Domain\Entity\User;
use LogicException;
use SensitiveParameter;

/**
 * Explicit response contract for POST /api/auth/login.
 *
 * Serialized to snake_case JSON via Symfony Serializer ($this->json()).
 */
final readonly class LoginResponse
{
    public function __construct(
        #[SensitiveParameter]
        public string $accessToken,
        public int $expiresIn,
        public int $userId,
        public int $clubId,
        public UserRole $role,
        public string $tokenType = 'Bearer',
    ) {
    }

    public static function fromUser(
        User $user,
        #[SensitiveParameter]
        string $accessToken,
        int $expiresIn,
    ): self {
        if ($user->id === null || $user->club->id === null) {
            throw new LogicException('Cannot build LoginResponse for an unpersisted user or club.');
        }

        return new self(
            accessToken: $accessToken,
            expiresIn: $expiresIn,
            userId: $user->id,
            clubId: $user->club->id,
            role: $user->role,
        );
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'accessToken' => '[REDACTED]',
            'tokenType' => $this->tokenType,
            'expiresIn' => $this->expiresIn,
            'userId' => $this->userId,
            'clubId' => $this->clubId,
            'role' => $this->role->value,
        ];
    }
}
