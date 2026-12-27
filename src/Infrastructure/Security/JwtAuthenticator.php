<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\Entity\User;
use App\Infrastructure\Persistence\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Stateless Bearer JWT authenticator and 401 entry point for the /api firewall.
 */
final class JwtAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly JwtTokenService $jwtTokenService,
        private readonly UserRepository $userRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(Request $request): bool
    {
        // Returning false when Authorization is absent/empty lets access_control invoke start() (401 AUTHENTICATION_REQUIRED).
        return trim((string) $request->headers->get('Authorization', '')) !== '';
    }

    public function authenticate(Request $request): Passport
    {
        $authorizationHeader = trim((string) $request->headers->get('Authorization', ''));
        if (preg_match('/^Bearer\s+(\S+)$/i', $authorizationHeader, $matches) !== 1) {
            throw new CustomUserMessageAuthenticationException('Authorization header must use Bearer token format.');
        }

        $claims = $this->jwtTokenService->verifyToken($matches[1]);

        return new SelfValidatingPassport(
            new UserBadge(
                (string) $claims['user_id'],
                function () use ($claims): User {
                    $user = $this->userRepository->findById($claims['user_id']);
                    if ($user === null || $user->club->id !== $claims['club_id']) {
                        throw new CustomUserMessageAuthenticationException('Invalid access token.');
                    }

                    return $user;
                },
            ),
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // Returning null lets the request proceed to routing/authorization/controller.
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): JsonResponse
    {
        $message = $exception instanceof CustomUserMessageAuthenticationException
            ? $exception->getMessageKey()
            : 'Invalid access token.';

        $this->logger->warning('JWT authentication failed.', [
            'event' => 'auth.jwt.failed',
            'path' => $request->getPathInfo(),
            'reason' => $message,
        ]);

        return $this->unauthorizedResponse($request, 'INVALID_TOKEN', $message);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->unauthorizedResponse(
            $request,
            'AUTHENTICATION_REQUIRED',
            'Authentication is required.',
        );
    }

    private function unauthorizedResponse(Request $request, string $errorCode, string $message): JsonResponse
    {
        $error = [
            'code' => $errorCode,
            'message' => $message,
        ];

        $requestId = $request->attributes->get('request_id');
        if (is_string($requestId) && $requestId !== '') {
            $error['request_id'] = $requestId;
        }

        return new JsonResponse(
            data: ['error' => $error],
            status: Response::HTTP_UNAUTHORIZED,
            headers: ['WWW-Authenticate' => 'Bearer'],
        );
    }
}
