<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application;

use App\Application\ProcessPaymentHandler;
use App\Http\Dto\PayInvoiceRequest;
use App\Domain\Enum\PaymentStatus;
use App\Domain\Enum\UserRole;
use App\Domain\Exception\IdempotencyConflictException;
use App\Domain\Exception\InvoiceAlreadyPaidException;
use App\Domain\Exception\PaymentDeclinedException;
use App\Domain\Exception\PaymentValidationException;
use App\Domain\Exception\ResourceNotFoundException;
use App\Domain\ValueObject\Money;
use App\Domain\Entity\Club;
use App\Domain\Entity\Invoice;
use App\Domain\Entity\OutboxEvent;
use App\Domain\Entity\Payment;
use App\Domain\Entity\User;
use App\Infrastructure\Persistence\InvoiceRepository;
use App\Infrastructure\Persistence\PaymentRepository;
use App\Infrastructure\Security\InvoiceVoter;
use App\Infrastructure\Outbox\OutboxEventFactory;
use App\Domain\Gateway\PaymentGatewayInterface;
use App\Infrastructure\Observability\PaymentTelemetry;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class ProcessPaymentHandlerTest extends TestCase
{
    private DateTimeImmutable $fixedNow;

    protected function setUp(): void
    {
        $this->fixedNow = new DateTimeImmutable('2026-12-27T12:00:00Z');
    }

    #[Test]
    public function processesOpenInvoiceAndPersistsPaymentAndOutboxEvent(): void
    {
        [$club, $alice, $invoice] = $this->createFixture();

        /** @var list<object> $persisted */
        $persisted = [];
        $entityManager = $this->createEntityManagerStub($persisted, generatedPaymentId: 101);

        $invoiceRepo = $this->createStub(InvoiceRepository::class);
        $invoiceRepo->method('findForUpdate')->willReturn($invoice);

        $paymentRepo = $this->createStub(PaymentRepository::class);
        $paymentRepo->method('findByClubAndIdempotencyKey')->willReturn(null);

        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->once())
            ->method('charge')
            ->with(
                1,
                10,
                self::callback(static fn (Money $m): bool => $m->equals(Money::positive(4999, 'EUR'))),
                'card',
                'idem-happy-001',
            )
            ->willReturn('gw_sim_happy_101');

        $authChecker = $this->createAuthorizationCheckerStub(true);

        $handler = $this->createHandler($entityManager, $invoiceRepo, $paymentRepo, $gateway, $authChecker);
        $response = $handler->handle(
            10,
            $alice,
            new PayInvoiceRequest(4999, 'EUR', 'card', 'idem-happy-001'),
        );

        self::assertSame(101, $response->id);
        self::assertSame(10, $response->invoiceId);
        self::assertSame(1, $response->clubId);
        self::assertSame(100, $response->paidByUserId);
        self::assertSame(4999, $response->amountCents);
        self::assertSame('49.99 EUR', $response->amountFormatted);
        self::assertSame(PaymentStatus::Succeeded, $response->status);
        self::assertSame('gw_sim_happy_101', $response->gatewayReference);
        self::assertFalse($response->idempotentReplay);
        self::assertEquals($this->fixedNow, $response->createdAt);

        self::assertTrue($invoice->isPaid());
        self::assertEquals($this->fixedNow, $invoice->paidAt);

        self::assertCount(2, $persisted);
        self::assertInstanceOf(Payment::class, $persisted[0]);
        self::assertInstanceOf(OutboxEvent::class, $persisted[1]);
        self::assertSame('billing.payment.succeeded', $persisted[1]->eventType);
        self::assertSame('payment', $persisted[1]->aggregateType);
        self::assertSame('101', $persisted[1]->aggregateId);
    }

    #[Test]
    public function returnsIdempotentReplayWithoutCallingGateway(): void
    {
        [$club, $alice, $invoice] = $this->createFixture();
        $invoice->markPaid($this->fixedNow->modify('-5 minutes'));

        $existingPayment = new Payment(
            club: $club,
            invoice: $invoice,
            paidBy: $alice,
            idempotencyKey: 'idem-replay-001',
            amountCents: 4999,
            currency: 'EUR',
            paymentMethod: 'card',
            status: PaymentStatus::Succeeded,
            gatewayReference: 'gw_sim_original',
            createdAt: $this->fixedNow->modify('-5 minutes'),
        );
        $this->setEntityId($existingPayment, 55);

        $persisted = [];
        $entityManager = $this->createEntityManagerStub($persisted);

        $invoiceRepo = $this->createStub(InvoiceRepository::class);
        $invoiceRepo->method('findForUpdate')->willReturn($invoice);

        $paymentRepo = $this->createStub(PaymentRepository::class);
        $paymentRepo->method('findByClubAndIdempotencyKey')->willReturn($existingPayment);

        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->never())->method('charge');

        $handler = $this->createHandler(
            $entityManager,
            $invoiceRepo,
            $paymentRepo,
            $gateway,
            $this->createAuthorizationCheckerStub(true),
        );

        $response = $handler->handle(
            10,
            $alice,
            new PayInvoiceRequest(4999, 'EUR', 'card', 'idem-replay-001'),
        );

        self::assertSame(55, $response->id);
        self::assertTrue($response->idempotentReplay);
        self::assertSame('gw_sim_original', $response->gatewayReference);
        self::assertSame([], $persisted);
    }

    #[Test]
    public function throwsConflictWhenIdempotencyKeyReusedWithDifferentPayload(): void
    {
        [$club, $alice, $invoice] = $this->createFixture();
        $existingPayment = new Payment(
            club: $club,
            invoice: $invoice,
            paidBy: $alice,
            idempotencyKey: 'idem-conflict-001',
            amountCents: 4999,
            currency: 'EUR',
            paymentMethod: 'card',
            status: PaymentStatus::Succeeded,
            gatewayReference: 'gw_sim_original',
            createdAt: $this->fixedNow,
        );
        $this->setEntityId($existingPayment, 55);

        $persisted = [];
        $entityManager = $this->createEntityManagerStub($persisted);

        $invoiceRepo = $this->createStub(InvoiceRepository::class);
        $invoiceRepo->method('findForUpdate')->willReturn($invoice);

        $paymentRepo = $this->createStub(PaymentRepository::class);
        $paymentRepo->method('findByClubAndIdempotencyKey')->willReturn($existingPayment);

        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->never())->method('charge');

        $handler = $this->createHandler(
            $entityManager,
            $invoiceRepo,
            $paymentRepo,
            $gateway,
            $this->createAuthorizationCheckerStub(true),
        );

        $this->expectException(IdempotencyConflictException::class);

        $handler->handle(
            10,
            $alice,
            new PayInvoiceRequest(4999, 'EUR', 'ideal', 'idem-conflict-001'),
        );
    }

    #[Test]
    public function throwsAlreadyPaidWhenInvoiceIsNotOpenAndKeyIsNew(): void
    {
        [, $alice, $invoice] = $this->createFixture();
        $invoice->markPaid($this->fixedNow->modify('-1 day'));

        $persisted = [];
        $entityManager = $this->createEntityManagerStub($persisted);

        $invoiceRepo = $this->createStub(InvoiceRepository::class);
        $invoiceRepo->method('findForUpdate')->willReturn($invoice);

        $paymentRepo = $this->createStub(PaymentRepository::class);
        $paymentRepo->method('findByClubAndIdempotencyKey')->willReturn(null);

        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->never())->method('charge');

        $handler = $this->createHandler(
            $entityManager,
            $invoiceRepo,
            $paymentRepo,
            $gateway,
            $this->createAuthorizationCheckerStub(true),
        );

        $this->expectException(InvoiceAlreadyPaidException::class);

        $handler->handle(
            10,
            $alice,
            new PayInvoiceRequest(4999, 'EUR', 'card', 'idem-new-key-001'),
        );
    }

    #[Test]
    public function throwsValidationErrorOnAmountOrCurrencyMismatch(): void
    {
        [, $alice, $invoice] = $this->createFixture();

        $persisted = [];
        $entityManager = $this->createEntityManagerStub($persisted);

        $invoiceRepo = $this->createStub(InvoiceRepository::class);
        $invoiceRepo->method('findForUpdate')->willReturn($invoice);

        $paymentRepo = $this->createStub(PaymentRepository::class);
        $paymentRepo->method('findByClubAndIdempotencyKey')->willReturn(null);

        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->never())->method('charge');

        $handler = $this->createHandler(
            $entityManager,
            $invoiceRepo,
            $paymentRepo,
            $gateway,
            $this->createAuthorizationCheckerStub(true),
        );

        $this->expectException(PaymentValidationException::class);

        $handler->handle(
            10,
            $alice,
            new PayInvoiceRequest(1000, 'USD', 'card', 'idem-mismatch-001'),
        );
    }

    #[Test]
    public function propagatesGatewayDeclineAndLeavesInvoiceOpen(): void
    {
        [, $alice, $invoice] = $this->createFixture();

        $persisted = [];
        $entityManager = $this->createEntityManagerStub($persisted);

        $invoiceRepo = $this->createStub(InvoiceRepository::class);
        $invoiceRepo->method('findForUpdate')->willReturn($invoice);

        $paymentRepo = $this->createStub(PaymentRepository::class);
        $paymentRepo->method('findByClubAndIdempotencyKey')->willReturn(null);

        $gateway = $this->createStub(PaymentGatewayInterface::class);
        $gateway->method('charge')->willThrowException(
            new PaymentDeclinedException('Card was declined by the simulated payment gateway.'),
        );

        $handler = $this->createHandler(
            $entityManager,
            $invoiceRepo,
            $paymentRepo,
            $gateway,
            $this->createAuthorizationCheckerStub(true),
        );

        try {
            $handler->handle(
                10,
                $alice,
                new PayInvoiceRequest(4999, 'EUR', 'card_declined', 'idem-decline-001'),
            );
            self::fail('Expected PaymentDeclinedException to be thrown.');
        } catch (PaymentDeclinedException $exception) {
            self::assertSame(502, $exception->statusCode);
            self::assertTrue($invoice->isOpen());
            self::assertSame([], $persisted);
        }
    }

    #[Test]
    public function throwsAccessDeniedBeforeCheckingIdempotencyOrGateway(): void
    {
        [, $alice, $invoice] = $this->createFixture();

        $persisted = [];
        $entityManager = $this->createEntityManagerStub($persisted);

        $invoiceRepo = $this->createStub(InvoiceRepository::class);
        $invoiceRepo->method('findForUpdate')->willReturn($invoice);

        $paymentRepo = $this->createMock(PaymentRepository::class);
        $paymentRepo->expects($this->never())->method('findByClubAndIdempotencyKey');

        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->never())->method('charge');

        $handler = $this->createHandler(
            $entityManager,
            $invoiceRepo,
            $paymentRepo,
            $gateway,
            $this->createAuthorizationCheckerStub(false),
        );

        $this->expectException(AccessDeniedException::class);

        $handler->handle(
            10,
            $alice,
            new PayInvoiceRequest(4999, 'EUR', 'card', 'idem-unauth-001'),
        );
    }

    #[Test]
    public function throwsNotFoundWhenInvoiceDoesNotExist(): void
    {
        [, $alice] = $this->createFixture();

        $persisted = [];
        $entityManager = $this->createEntityManagerStub($persisted);

        $invoiceRepo = $this->createStub(InvoiceRepository::class);
        $invoiceRepo->method('findForUpdate')->willReturn(null);

        $paymentRepo = $this->createStub(PaymentRepository::class);
        $gateway = $this->createStub(PaymentGatewayInterface::class);

        $handler = $this->createHandler(
            $entityManager,
            $invoiceRepo,
            $paymentRepo,
            $gateway,
            $this->createAuthorizationCheckerStub(true),
        );

        $this->expectException(ResourceNotFoundException::class);

        $handler->handle(
            999,
            $alice,
            new PayInvoiceRequest(4999, 'EUR', 'card', 'idem-missing-001'),
        );
    }

    private function createHandler(
        EntityManagerInterface $entityManager,
        InvoiceRepository $invoices,
        PaymentRepository $payments,
        PaymentGatewayInterface $paymentGateway,
        AuthorizationCheckerInterface $authorizationChecker,
    ): ProcessPaymentHandler {
        $normalizer = $this->createStub(NormalizerInterface::class);
        $normalizer->method('normalize')->willReturn(['payment_id' => 101, 'status' => 'SUCCEEDED']);

        return new ProcessPaymentHandler(
            entityManager: $entityManager,
            invoices: $invoices,
            payments: $payments,
            paymentGateway: $paymentGateway,
            outboxEventFactory: new OutboxEventFactory($normalizer),
            authorizationChecker: $authorizationChecker,
            clock: new MockClock($this->fixedNow),
            logger: new NullLogger(),
            telemetry: new PaymentTelemetry(),
        );
    }

    /**
     * @param list<object> $persisted
     */
    private function createEntityManagerStub(array &$persisted, int $generatedPaymentId = 101): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $callback): mixed => $callback($entityManager),
        );
        $entityManager->method('persist')->willReturnCallback(
            function (object $entity) use (&$persisted): void {
                $persisted[] = $entity;
            },
        );
        $entityManager->method('flush')->willReturnCallback(
            function () use (&$persisted, $generatedPaymentId): void {
                foreach ($persisted as $entity) {
                    if ($entity instanceof Payment && $entity->id === null) {
                        $this->setEntityId($entity, $generatedPaymentId);
                    }
                }
            },
        );

        return $entityManager;
    }

    private function createAuthorizationCheckerStub(bool $granted): AuthorizationCheckerInterface
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')
            ->willReturnCallback(static fn (mixed $attribute): bool => $attribute === InvoiceVoter::PAY && $granted);

        return $checker;
    }

    /** @return array{Club, User, Invoice} */
    private function createFixture(): array
    {
        $createdAt = new DateTimeImmutable('2026-12-01T00:00:00Z', new DateTimeZone('UTC'));
        $club = new Club('Amsterdam Fit Club', $createdAt);
        $this->setEntityId($club, 1);

        $alice = new User($club, 'alice@amsterdamfit.test', 'hashed-password', UserRole::Member, $createdAt);
        $this->setEntityId($alice, 100);

        $invoice = new Invoice(
            club: $club,
            member: $alice,
            amountCents: 4999,
            currency: 'EUR',
            description: 'Monthly Membership',
            dueAt: $createdAt->modify('+7 days'),
            createdAt: $createdAt,
        );
        $this->setEntityId($invoice, 10);

        return [$club, $alice, $invoice];
    }

    private function setEntityId(object $entity, int $id): void
    {
        $property = new ReflectionProperty($entity, 'id');
        $property->setValue($entity, $id);
    }
}
