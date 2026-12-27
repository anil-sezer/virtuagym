<?php

declare(strict_types=1);

namespace App\Application;

use App\Http\Dto\PayInvoiceRequest;
use App\Http\Dto\PaymentResponse;
use App\Domain\Enum\PaymentStatus;
use App\Domain\Event\PaymentSucceededEvent;
use App\Domain\Exception\IdempotencyConflictException;
use App\Domain\Exception\InvoiceAlreadyPaidException;
use App\Domain\Exception\PaymentValidationException;
use App\Domain\Exception\ResourceNotFoundException;
use App\Domain\ValueObject\Money;
use App\Domain\Entity\Invoice;
use App\Domain\Entity\Payment;
use App\Domain\Entity\User;
use App\Infrastructure\Persistence\InvoiceRepository;
use App\Infrastructure\Persistence\PaymentRepository;
use App\Infrastructure\Security\InvoiceVoter;
use App\Infrastructure\Outbox\OutboxEventFactory;
use App\Domain\Gateway\PaymentGatewayInterface;
use App\Infrastructure\Observability\PaymentTelemetry;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Core transactional payment orchestration use-case.
 *
 * Serializes concurrent attempts on the target invoice with a PostgreSQL row lock
 * (SELECT ... FOR UPDATE), enforces authorization and tenant-scoped idempotency,
 * charges the configured PSP, and atomically commits Payment + Invoice::markPaid() + OutboxEvent.
 */
final readonly class ProcessPaymentHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private InvoiceRepository $invoices,
        private PaymentRepository $payments,
        private PaymentGatewayInterface $paymentGateway,
        private OutboxEventFactory $outboxEventFactory,
        private AuthorizationCheckerInterface $authorizationChecker,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private PaymentTelemetry $telemetry,
    ) {
    }

    public function handle(int $invoiceId, User $actor, PayInvoiceRequest $request): PaymentResponse
    {
        $this->assertPersistedActor($actor);

        // PayInvoiceRequest is already validated (Regex/Choice constraints), so no re-normalization here.
        $attempt = new PaymentAttempt(
            actor: $actor,
            amount: Money::positive($request->amountCents, $request->currency),
            paymentMethod: $request->paymentMethod,
            idempotencyKey: $request->idempotencyKey,
            requestedAt: $this->clock->now()->setTimezone(new DateTimeZone('UTC')),
        );

        $response = $this->telemetry->tracePaymentProcess(
            clubId: $actor->club->persistedId(),
            invoiceId: $invoiceId,
            currency: $attempt->amount->currency,
            paymentMethod: $attempt->paymentMethod,
            operation: fn (): PaymentResponse => $this->entityManager->wrapInTransaction(
                fn (): PaymentResponse => $this->executePaymentTransaction($invoiceId, $attempt),
            ),
        );

        // Emit structured audit logs only AFTER wrapInTransaction() has committed to PostgreSQL.
        $this->logPaymentOutcome($response);

        return $response;
    }

    private function executePaymentTransaction(int $invoiceId, PaymentAttempt $attempt): PaymentResponse
    {
        $invoice = $this->lockAndAuthorizeInvoice($invoiceId);

        $replay = $this->findIdempotentReplay($invoiceId, $invoice, $attempt);
        if ($replay !== null) {
            return $replay;
        }

        $this->assertInvoicePayable($invoiceId, $invoice, $attempt->amount);

        // On decline, PaymentDeclinedException bubbles out of wrapInTransaction(),
        // rolling back the transaction and closing the EntityManager with zero partial writes.
        $clubId = $invoice->club->persistedId();
        $gatewayReference = $this->telemetry->tracePspCharge(
            clubId: $clubId,
            invoiceId: $invoiceId,
            currency: $attempt->amount->currency,
            paymentMethod: $attempt->paymentMethod,
            operation: fn (): string => $this->paymentGateway->charge(
                clubId: $clubId,
                invoiceId: $invoiceId,
                amount: $attempt->amount,
                paymentMethod: $attempt->paymentMethod,
                idempotencyKey: $attempt->idempotencyKey,
            ),
        );

        return $this->recordPaymentAndOutbox($invoice, $attempt, $gatewayReference);
    }

    private function assertPersistedActor(User $actor): void
    {
        if ($actor->id === null || $actor->club->id === null) {
            throw new LogicException('Cannot process a payment for an unpersisted user or club.');
        }
    }

    private function lockAndAuthorizeInvoice(int $invoiceId): Invoice
    {
        // Lock the target invoice row first (SELECT ... FOR UPDATE) so concurrent retries
        // and duplicate submissions serialize cleanly before reading payment/invoice state.
        $invoice = $this->invoices->findForUpdate($invoiceId);
        if ($invoice === null) {
            throw ResourceNotFoundException::invoice($invoiceId);
        }

        // Authorize via InvoiceVoter (tenant club_id + owner/admin role) before inspecting
        // any payment records or idempotency keys, preventing same-club IDOR leaks.
        if (!$this->authorizationChecker->isGranted(InvoiceVoter::PAY, $invoice)) {
            throw new AccessDeniedException('You are not allowed to pay this invoice.');
        }

        return $invoice;
    }

    private function findIdempotentReplay(int $invoiceId, Invoice $invoice, PaymentAttempt $attempt): ?PaymentResponse
    {
        // Checked AFTER acquiring the invoice row lock so a concurrent retry waiting on
        // the lock sees the newly committed payment and replays 200 OK instead of 409.
        // Scoped by the locked invoice's club (the tenant anchor; InvoiceVoter guarantees it equals the actor's club).
        $existingPayment = $this->payments->findByClubAndIdempotencyKey($invoice->club, $attempt->idempotencyKey);
        if ($existingPayment === null) {
            return null;
        }

        if (!$existingPayment->matchesRequest($invoiceId, $attempt->amount, $attempt->paymentMethod)) {
            throw new IdempotencyConflictException($attempt->idempotencyKey);
        }

        return PaymentResponse::fromEntity($existingPayment, idempotentReplay: true);
    }

    private function assertInvoicePayable(int $invoiceId, Invoice $invoice, Money $requestedAmount): void
    {
        if (!$invoice->isOpen()) {
            throw new InvoiceAlreadyPaidException($invoiceId);
        }

        $invoiceAmount = $invoice->amount();
        if (!$invoiceAmount->equals($requestedAmount)) {
            throw new PaymentValidationException(
                'Payment amount and currency must exactly match the invoice.',
                [
                    'expected_amount_cents' => $invoiceAmount->amountCents,
                    'expected_currency' => $invoiceAmount->currency,
                    'provided_amount_cents' => $requestedAmount->amountCents,
                    'provided_currency' => $requestedAmount->currency,
                ],
            );
        }
    }

    private function recordPaymentAndOutbox(Invoice $invoice, PaymentAttempt $attempt, string $gatewayReference): PaymentResponse {
        $payment = new Payment(
            club: $invoice->club,
            invoice: $invoice,
            paidBy: $attempt->actor,
            idempotencyKey: $attempt->idempotencyKey,
            amountCents: $attempt->amount->amountCents,
            currency: $attempt->amount->currency,
            paymentMethod: $attempt->paymentMethod,
            status: PaymentStatus::Succeeded,
            gatewayReference: $gatewayReference,
            createdAt: $attempt->requestedAt,
        );

        $this->entityManager->persist($payment);
        $invoice->markPaid($attempt->requestedAt);

        // Flush inside the open transaction so PostgreSQL assigns $payment->id before
        // building the OutboxEvent payload and PaymentResponse.
        $this->entityManager->flush();

        // No explicit flush needed: wrapInTransaction() calls flush() again before COMMIT,
        // so the outbox row is written atomically with the payment and invoice update.
        $outboxEvent = $this->outboxEventFactory->fromDomainEvent(PaymentSucceededEvent::fromPayment($payment));
        $this->entityManager->persist($outboxEvent);

        return PaymentResponse::fromEntity($payment, idempotentReplay: false);
    }

    private function logPaymentOutcome(PaymentResponse $response): void
    {
        $context = [
            'payment_id' => $response->id,
            'invoice_id' => $response->invoiceId,
            'club_id' => $response->clubId,
            'paid_by_user_id' => $response->paidByUserId,
            'idempotency_key' => $response->idempotencyKey,
        ];

        if ($response->idempotentReplay) {
            $this->logger->info('Idempotent payment replay returned.', [
                'event' => 'payment.idempotent_replay',
                ...$context,
            ]);

            return;
        }

        $this->logger->info('Invoice payment processed and committed.', [
            'event' => 'payment.succeeded',
            ...$context,
            'amount_cents' => $response->amountCents,
            'currency' => $response->currency,
            'payment_method' => $response->paymentMethod,
            'gateway_reference' => $response->gatewayReference,
        ]);
    }
}
