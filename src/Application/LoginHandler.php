<?php

declare(strict_types=1);

namespace App\Application;

use App\Http\Dto\LoginRequest;
use App\Http\Dto\LoginResponse;
use App\Domain\Exception\AuthenticationFailedException;
use App\Infrastructure\Persistence\UserRepository;
use App\Infrastructure\Security\JwtTokenService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Authenticates club users with Argon2id/bcrypt password verification,
 * transparent hash upgrades, and stateless HS256 JWT issuance.
 */
final readonly class LoginHandler
{
    public function __construct(
        private UserRepository $users,
        private UserPasswordHasherInterface $passwordHasher,
        private JwtTokenService $jwtTokenService,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(LoginRequest $request, ?DateTimeImmutable $now = null): LoginResponse
    {
        $user = $this->users->findByEmail($request->email);
        if ($user === null || !$this->passwordHasher->isPasswordValid($user, $request->password)) {
            // Never log plaintext passwords or email PII; return an identical 401 message to prevent account enumeration.
            $this->logger->warning('Authentication failed.', [
                'event' => 'auth.login_failed',
                'reason' => $user === null ? 'unknown_user' : 'invalid_password',
                'user_id' => $user?->id,
            ]);

            throw new AuthenticationFailedException();
        }

        // Upgrade legacy or lower-cost password hashes transparently without requiring a user reset.
        if ($this->passwordHasher->needsRehash($user)) {
            $user->updatePasswordHash($this->passwordHasher->hashPassword($user, $request->password));
            $this->entityManager->flush();

            $this->logger->info('User password hash upgraded on login.', [
                'event' => 'auth.password_rehashed',
                'user_id' => $user->id,
            ]);
        }

        $accessToken = $this->jwtTokenService->issueToken($user, $now);
        $response = LoginResponse::fromUser($user, $accessToken, $this->jwtTokenService->ttlSeconds);

        $this->logger->info('User authenticated successfully.', [
            'event' => 'auth.login_succeeded',
            'user_id' => $response->userId,
            'club_id' => $response->clubId,
            'role' => $response->role->value,
        ]);

        return $response;
    }
}
