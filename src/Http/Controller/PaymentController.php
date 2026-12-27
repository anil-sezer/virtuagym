<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Application\GetInvoiceHandler;
use App\Application\ProcessPaymentHandler;
use App\Http\Dto\PayInvoiceRequest;
use App\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Protected invoice inspection and payment endpoints (HTTP response exit point).
 *
 * All routes here sit behind the stateless `api` firewall (JwtAuthenticator).
 */
final class PaymentController extends AbstractController
{
    public function __construct(
        private readonly GetInvoiceHandler $getInvoice,
        private readonly ProcessPaymentHandler $processPayment,
    ) {
    }

    #[Route(
        path: '/api/invoices/{invoiceId}',
        name: 'api_invoices_show',
        requirements: ['invoiceId' => Requirement::POSITIVE_INT],
        methods: ['GET'],
    )]
    public function show(int $invoiceId): JsonResponse
    {
        return $this->json($this->getInvoice->handle($invoiceId), Response::HTTP_OK);
    }

    /**
     * Primary end-to-end payment endpoint.
     *
     * Authorization (`InvoiceVoter::PAY`) is enforced inside ProcessPaymentHandler
     * after acquiring the PostgreSQL `SELECT ... FOR UPDATE` row lock, avoiding an
     * extra unlocked query and preventing TOCTOU gaps.
     */
    #[Route(
        path: '/api/invoices/{invoiceId}/payments',
        name: 'api_invoices_pay',
        requirements: ['invoiceId' => Requirement::POSITIVE_INT],
        methods: ['POST'],
    )]
    public function pay(
        int $invoiceId,
        #[CurrentUser]
        User $actor,
        #[MapRequestPayload(acceptFormat: 'json')]
        PayInvoiceRequest $request,
    ): JsonResponse {
        $response = $this->processPayment->handle($invoiceId, $actor, $request);
        $statusCode = $response->idempotentReplay ? Response::HTTP_OK : Response::HTTP_CREATED;

        return $this->json($response, $statusCode);
    }
}
