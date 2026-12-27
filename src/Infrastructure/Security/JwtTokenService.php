<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\Enum\UserRole;
use App\Domain\Entity\User;
use DateTimeImmutable;
use DomainException;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use stdClass;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Throwable;
use UnexpectedValueException;

/**
 * Issues and verifies HS256 JWT access tokens via firebase/php-jwt.
 */
final readonly class JwtTokenService
{
    private const string ALGORITHM = 'HS256';
    private const string ISSUER = 'gymbilling-api';
    private const int MIN_SECRET_BYTES = 32;

    public function __construct(
        #[SensitiveParameter]
        private string $secret,
        public int $ttlSeconds,
    ) {
        if (strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new InvalidArgumentException(sprintf('JWT secret must be at least %d bytes for %s.', self::MIN_SECRET_BYTES, self::ALGORITHM));
        }

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('JWT TTL must be a positive number of seconds.');
        }
    }

    public function issueToken(User $user, ?DateTimeImmutable $now = null): string
    {
        $userId = $user->id;
        $clubId = $user->club->id;
        if ($userId === null || $clubId === null) {
            throw new LogicException('Cannot issue a JWT for an unpersisted user or club.');
        }

        $issuedAt = ($now ?? new DateTimeImmutable())->getTimestamp();

        $payload = [
            'iss' => self::ISSUER,
            'sub' => (string) $userId,
            'club_id' => $clubId,
            'role' => $user->role->value,
            'iat' => $issuedAt,
            'nbf' => $issuedAt,
            'exp' => $issuedAt + $this->ttlSeconds,
        ];

        return JWT::encode($payload, $this->secret, self::ALGORITHM);
    }

    /**
     * Verifies signature, expiration, issuer, and claim types.
     *
     * @return array{user_id: positive-int, club_id: positive-int, role: UserRole, issued_at: int, expires_at: int}
     */
    public function verifyToken(string $token): array
    {
        $trimmedToken = trim($token);
        if ($trimmedToken === '') {
            throw $this->invalidToken();
        }

        try {
            $decoded = JWT::decode($trimmedToken, new Key($this->secret, self::ALGORITHM));
        } catch (ExpiredException $e) {
            throw new CustomUserMessageAuthenticationException('Access token has expired.', previous: $e);
        } catch (BeforeValidException|SignatureInvalidException|UnexpectedValueException|DomainException $e) {
            throw $this->invalidToken($e);
        }

        if ($this->requireStringClaim($decoded, 'iss') !== self::ISSUER) {
            throw $this->invalidToken();
        }

        $userId = $this->requirePositiveIntStringClaim($decoded, 'sub');
        $clubId = $this->requirePositiveIntClaim($decoded, 'club_id');
        $role = UserRole::tryFrom($this->requireStringClaim($decoded, 'role')) ?? throw $this->invalidToken();
        $issuedAt = $this->requireIntClaim($decoded, 'iat');
        $expiresAt = $this->requireIntClaim($decoded, 'exp');

        if ($expiresAt <= $issuedAt) {
            throw $this->invalidToken();
        }

        return [
            'user_id' => $userId,
            'club_id' => $clubId,
            'role' => $role,
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ];
    }

    private function requireStringClaim(stdClass $decoded, string $claim): string
    {
        if (!property_exists($decoded, $claim)) {
            throw $this->invalidToken();
        }

        $value = $decoded->{$claim};
        if (!is_string($value)) {
            throw $this->invalidToken();
        }

        return $value;
    }

    private function requireIntClaim(stdClass $decoded, string $claim): int
    {
        if (!property_exists($decoded, $claim)) {
            throw $this->invalidToken();
        }

        $value = $decoded->{$claim};
        if (!is_int($value)) {
            throw $this->invalidToken();
        }

        return $value;
    }

    /** @return positive-int */
    private function requirePositiveIntClaim(stdClass $decoded, string $claim): int
    {
        $value = $this->requireIntClaim($decoded, $claim);
        if ($value <= 0) {
            throw $this->invalidToken();
        }

        return $value;
    }

    /** @return positive-int */
    private function requirePositiveIntStringClaim(stdClass $decoded, string $claim): int
    {
        $raw = $this->requireStringClaim($decoded, $claim);
        if (!ctype_digit($raw)) {
            throw $this->invalidToken();
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if (!is_int($value) || $value <= 0) {
            throw $this->invalidToken();
        }

        return $value;
    }

    private function invalidToken(?Throwable $previous = null): CustomUserMessageAuthenticationException
    {
        return new CustomUserMessageAuthenticationException('Invalid access token.', previous: $previous);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'secret' => '[REDACTED]',
            'ttlSeconds' => $this->ttlSeconds,
        ];
    }
}
