<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Application\LoginHandler;
use App\Http\Dto\LoginRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public credential exchange endpoint issuing stateless HS256 JWTs.
 */
final class AuthController extends AbstractController
{
    public function __construct(
        private readonly LoginHandler $loginHandler,
    ) {
    }

    #[Route('/api/auth/login', name: 'api_auth_login', methods: ['POST'])]
    public function login(
        #[MapRequestPayload(acceptFormat: 'json')]
        LoginRequest $request,
    ): JsonResponse {
        $response = $this->loginHandler->handle($request);

        return $this->json($response, Response::HTTP_OK);
    }
}
