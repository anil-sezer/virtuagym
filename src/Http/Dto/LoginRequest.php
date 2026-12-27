<?php

declare(strict_types=1);

namespace App\Http\Dto;

use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Validated request payload for POST /api/auth/login.
 */
final readonly class LoginRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Email is required.')]
        #[Assert\Email(message: 'Email must be a valid email address.')]
        #[Assert\Length(max: 180, maxMessage: 'Email cannot exceed {{ limit }} characters.')]
        public string $email = '',

        #[Assert\NotBlank(message: 'Password is required.')]
        // Caps input length to prevent CPU/memory DoS against Argon2id/bcrypt hashing
        #[Assert\Length(max: 4096, maxMessage: 'Password cannot exceed {{ limit }} characters.')]
        #[SensitiveParameter]
        public string $password = '',
    ) {
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return [
            'email' => '[REDACTED]',
            'password' => '[REDACTED]',
        ];
    }
}
