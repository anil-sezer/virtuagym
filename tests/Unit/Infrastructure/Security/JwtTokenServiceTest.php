<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Security;

use App\Domain\Enum\UserRole;
use App\Domain\Entity\Club;
use App\Domain\Entity\User;
use App\Infrastructure\Security\JwtTokenService;
use DateTimeImmutable;
use Firebase\JWT\JWT;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

final class JwtTokenServiceTest extends TestCase
{
    private const string VALID_SECRET = 'test-jwt-secret-that-is-well-over-32-bytes-long!';
    private const string OTHER_SECRET = 'different-jwt-secret-also-at-least-32-bytes-long';

    #[Test]
    public function issuesAndVerifiesValidTokenRoundTrip(): void
    {
        $service = new JwtTokenService(self::VALID_SECRET, 900);
        $user = $this->createPersistedUser(userId: 42, clubId: 7, role: UserRole::Member);
        $issuedAt = new DateTimeImmutable();

        $token = $service->issueToken($user, $issuedAt);
        $claims = $service->verifyToken($token);

        self::assertSame(42, $claims['user_id']);
        self::assertSame(7, $claims['club_id']);
        self::assertSame(UserRole::Member, $claims['role']);
        self::assertSame($issuedAt->getTimestamp(), $claims['issued_at']);
        self::assertSame($issuedAt->getTimestamp() + 900, $claims['expires_at']);
    }

    #[Test]
    public function rejectsExpiredToken(): void
    {
        $service = new JwtTokenService(self::VALID_SECRET, 60);
        $user = $this->createPersistedUser(userId: 42, clubId: 7, role: UserRole::Member);
        $token = $service->issueToken($user, new DateTimeImmutable('-120 seconds'));

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->expectExceptionMessage('Access token has expired.');

        $service->verifyToken($token);
    }

    #[Test]
    public function rejectsTokenSignedWithWrongSecret(): void
    {
        $issuerService = new JwtTokenService(self::VALID_SECRET, 900);
        $verifierService = new JwtTokenService(self::OTHER_SECRET, 900);
        $user = $this->createPersistedUser(userId: 42, clubId: 7, role: UserRole::ClubAdmin);

        $token = $issuerService->issueToken($user, new DateTimeImmutable());

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->expectExceptionMessage('Invalid access token.');

        $verifierService->verifyToken($token);
    }

    #[Test]
    public function rejectsTokenWithWrongIssuer(): void
    {
        $service = new JwtTokenService(self::VALID_SECRET, 900);
        $now = time();

        $foreignToken = JWT::encode([
            'iss' => 'some-other-service',
            'sub' => '42',
            'club_id' => 7,
            'role' => UserRole::Member->value,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + 900,
        ], self::VALID_SECRET, 'HS256');

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->expectExceptionMessage('Invalid access token.');

        $service->verifyToken($foreignToken);
    }

    #[Test]
    public function rejectsWeakSecretShorterThan32Bytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 32 bytes');

        new JwtTokenService('too-short-secret-31-bytes-only!', 900);
    }

    #[Test]
    public function rejectsNonPositiveTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('positive number of seconds');

        new JwtTokenService(self::VALID_SECRET, 0);
    }

    #[Test]
    public function redactsSecretInDebugInfo(): void
    {
        $service = new JwtTokenService(self::VALID_SECRET, 900);

        self::assertSame(
            [
                'secret' => '[REDACTED]',
                'ttlSeconds' => 900,
            ],
            $service->__debugInfo(),
        );
    }

    private function createPersistedUser(int $userId, int $clubId, UserRole $role): User
    {
        $now = new DateTimeImmutable('2026-12-01T00:00:00Z');
        $club = new Club('Amsterdam Fit Club', $now);
        $this->setEntityId($club, $clubId);

        $user = new User($club, 'alice@amsterdamfit.test', 'hashed-password', $role, $now);
        $this->setEntityId($user, $userId);

        return $user;
    }

    private function setEntityId(object $entity, int $id): void
    {
        $property = new ReflectionProperty($entity, 'id');
        $property->setValue($entity, $id);
    }
}
