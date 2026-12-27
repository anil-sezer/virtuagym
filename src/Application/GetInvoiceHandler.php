<?php

declare(strict_types=1);

namespace App\Application;

use App\Http\Dto\InvoiceResponse;
use App\Domain\Exception\ResourceNotFoundException;
use App\Infrastructure\Persistence\InvoiceRepository;
use App\Infrastructure\Security\InvoiceVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Loads a single invoice and enforces tenant/ownership authorization before
 * projecting it into an explicit API response DTO.
 */
final readonly class GetInvoiceHandler
{
    public function __construct(
        private InvoiceRepository $invoices,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    public function handle(int $invoiceId): InvoiceResponse
    {
        $invoice = $this->invoices->findById($invoiceId);
        if ($invoice === null) {
            throw ResourceNotFoundException::invoice($invoiceId);
        }

        if (!$this->authorizationChecker->isGranted(InvoiceVoter::VIEW, $invoice)) {
            throw new AccessDeniedException('You are not allowed to view this invoice.');
        }

        return InvoiceResponse::fromEntity($invoice);
    }
}
