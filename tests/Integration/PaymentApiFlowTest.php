<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Enum\UserRole;
use App\Domain\Entity\Club;
use App\Domain\Entity\Invoice;
use App\Domain\Entity\User;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class PaymentApiFlowTest extends WebTestCase
{
    private KernelBrowser $client;
    private int $aliceInvoiceId = 0;
    private int $bobInvoiceId = 0;
    private int $charlieInvoiceId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->resetAndSeedDatabase();
    }

    #[Test]
    public function healthEndpointsReportLiveReadyAndSummaryWithTimestamps(): void
    {
        $this->client->request('GET', '/health/live');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $live = $this->decodeJsonResponse();
        self::assertSame('ok', $live['status']);

        $this->client->request('GET', '/health/ready');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $ready = $this->decodeJsonResponse();
        self::assertSame('ok', $ready['status']);
        self::assertIsArray($ready['checks']);
        self::assertIsArray($ready['checks']['database']);
        self::assertSame('up', $ready['checks']['database']['status']);

        $this->client->request('GET', '/health');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $summary = $this->decodeJsonResponse();
        self::assertSame('ok', $summary['status']);
        self::assertSame('gymbilling-payment-api', $summary['service']);
        self::assertIsArray($summary['time']);
        self::assertIsString($summary['time']['local']);
        self::assertIsString($summary['time']['utc']);
        self::assertIsString($summary['time']['timezone']);
        self::assertNotSame('', $summary['time']['local']);
        self::assertNotSame('', $summary['time']['utc']);
        self::assertNotSame('', $summary['time']['timezone']);
        self::assertIsArray($summary['checks']);
        self::assertIsArray($summary['checks']['database']);
        self::assertSame('up', $summary['checks']['database']['status']);
    }

    #[Test]
    public function rejectsMissingAndMalformedBearerTokens(): void
    {
        $this->client->request('GET', sprintf('/api/invoices/%d', $this->aliceInvoiceId));
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $missing = $this->decodeJsonResponse();
        self::assertIsArray($missing['error']);
        self::assertSame('AUTHENTICATION_REQUIRED', $missing['error']['code']);
        self::assertNotNull($this->client->getResponse()->headers->get('X-Request-Id'));

        $this->client->request(
            method: 'GET',
            uri: sprintf('/api/invoices/%d', $this->aliceInvoiceId),
            server: ['HTTP_AUTHORIZATION' => 'Basic not-a-bearer-token'],
        );
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $malformed = $this->decodeJsonResponse();
        self::assertIsArray($malformed['error']);
        self::assertSame('INVALID_TOKEN', $malformed['error']['code']);
    }

    #[Test]
    public function loginValidatesPayloadRejectsBadCredentialsAndIssuesJwt(): void
    {
        $this->jsonRequest('POST', '/api/auth/login', ['email' => 'not-an-email', 'password' => '']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $validationError = $this->decodeJsonResponse();
        self::assertIsArray($validationError['error']);
        self::assertSame('VALIDATION_FAILED', $validationError['error']['code']);

        $this->jsonRequest('POST', '/api/auth/login', [
            'email' => 'alice@amsterdamfit.test',
            'password' => 'WrongPassword999!',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $badCreds = $this->decodeJsonResponse();
        self::assertIsArray($badCreds['error']);
        self::assertSame('INVALID_CREDENTIALS', $badCreds['error']['code']);

        $this->jsonRequest('POST', '/api/auth/login', [
            'email' => 'alice@amsterdamfit.test',
            'password' => 'MemberPass123!',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $login = $this->decodeJsonResponse();
        self::assertSame('Bearer', $login['token_type']);
        self::assertSame('ROLE_MEMBER', $login['role']);
        self::assertIsString($login['access_token']);
        self::assertNotSame('', $login['access_token']);
    }

    #[Test]
    public function enforcesIdorAndCrossClubTenantIsolationAndAllowsSameClubAdmin(): void
    {
        $aliceToken = $this->login('alice@amsterdamfit.test', 'MemberPass123!');
        $amsterdamAdminToken = $this->login('admin@amsterdamfit.test', 'AdminPass123!');
        $rotterdamAdminToken = $this->login('admin@rotterdamiron.test', 'AdminPass123!');

        // Same-club IDOR: Alice cannot read or pay Bob's invoice
        $this->jsonRequest('GET', sprintf('/api/invoices/%d', $this->bobInvoiceId), token: $aliceToken);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->jsonRequest('POST', sprintf('/api/invoices/%d/payments', $this->bobInvoiceId), [
            'amount_cents' => 5999,
            'currency' => 'EUR',
            'payment_method' => 'card',
            'idempotency_key' => 'idor-attempt-001',
        ], $aliceToken);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Cross-club tenant isolation: Rotterdam admin cannot read or pay Amsterdam invoice
        $this->jsonRequest('GET', sprintf('/api/invoices/%d', $this->aliceInvoiceId), token: $rotterdamAdminToken);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->jsonRequest('POST', sprintf('/api/invoices/%d/payments', $this->aliceInvoiceId), [
            'amount_cents' => 4999,
            'currency' => 'EUR',
            'payment_method' => 'card',
            'idempotency_key' => 'cross-club-attempt-001',
        ], $rotterdamAdminToken);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Same-club admin CAN read and pay Bob's invoice in Amsterdam Fit Club
        $this->jsonRequest('GET', sprintf('/api/invoices/%d', $this->bobInvoiceId), token: $amsterdamAdminToken);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $bobInvoice = $this->decodeJsonResponse();
        self::assertSame('OPEN', $bobInvoice['status']);

        $this->jsonRequest('POST', sprintf('/api/invoices/%d/payments', $this->bobInvoiceId), [
            'amount_cents' => 5999,
            'currency' => 'EUR',
            'payment_method' => 'ideal',
            'idempotency_key' => 'admin-pays-bob-001',
        ], $amsterdamAdminToken);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $payment = $this->decodeJsonResponse();
        self::assertSame('SUCCEEDED', $payment['status']);
        self::assertFalse($payment['idempotent_replay']);
    }

    #[Test]
    public function endToEndPaymentFlowHandlesSuccessIdempotentReplayConflictAndAlreadyPaid(): void
    {
        $aliceToken = $this->login('alice@amsterdamfit.test', 'MemberPass123!');

        // 1. Inspect open invoice
        $this->jsonRequest('GET', sprintf('/api/invoices/%d', $this->aliceInvoiceId), token: $aliceToken);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $before = $this->decodeJsonResponse();
        self::assertSame('OPEN', $before['status']);
        self::assertNull($before['paid_at']);

        // 2. Pay invoice -> 201 Created
        $payload = [
            'amount_cents' => 4999,
            'currency' => 'EUR',
            'payment_method' => 'card',
            'idempotency_key' => 'alice-pay-dec-2026-001',
        ];
        $this->jsonRequest('POST', sprintf('/api/invoices/%d/payments', $this->aliceInvoiceId), $payload, $aliceToken);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $created = $this->decodeJsonResponse();
        self::assertSame($this->aliceInvoiceId, $created['invoice_id']);
        self::assertSame(4999, $created['amount_cents']);
        self::assertSame('49.99 EUR', $created['amount_formatted']);
        self::assertSame('SUCCEEDED', $created['status']);
        self::assertFalse($created['idempotent_replay']);

        // Verify durable PostgreSQL state (bypassing ORM Identity Map)
        $connection = $this->getDatabaseConnection();
        self::assertSame('PAID', $connection->fetchOne('SELECT status FROM invoices WHERE id = ?', [$this->aliceInvoiceId]));
        self::assertNotNull($connection->fetchOne('SELECT paid_at FROM invoices WHERE id = ?', [$this->aliceInvoiceId]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM payments WHERE invoice_id = ?', [$this->aliceInvoiceId]));
        self::assertSame(
            1,
            (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM outbox_events WHERE event_type = ? AND aggregate_id = ?',
                ['billing.payment.succeeded', (string) $created['id']],
            ),
        );

        // 3. Identical retry -> 200 OK idempotent replay, still only 1 payment & 1 outbox row
        $this->jsonRequest('POST', sprintf('/api/invoices/%d/payments', $this->aliceInvoiceId), $payload, $aliceToken);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $replayed = $this->decodeJsonResponse();
        self::assertSame($created['id'], $replayed['id']);
        self::assertSame($created['gateway_reference'], $replayed['gateway_reference']);
        self::assertTrue($replayed['idempotent_replay']);

        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM payments WHERE invoice_id = ?', [$this->aliceInvoiceId]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));

        // 4. Same idempotency key with different payload -> 409 IDEMPOTENCY_KEY_CONFLICT
        $this->jsonRequest('POST', sprintf('/api/invoices/%d/payments', $this->aliceInvoiceId), [
            'amount_cents' => 4999,
            'currency' => 'EUR',
            'payment_method' => 'sepa_debit',
            'idempotency_key' => 'alice-pay-dec-2026-001',
        ], $aliceToken);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $conflict = $this->decodeJsonResponse();
        self::assertIsArray($conflict['error']);
        self::assertSame('IDEMPOTENCY_KEY_CONFLICT', $conflict['error']['code']);

        // 5. New idempotency key on already-paid invoice -> 409 INVOICE_ALREADY_PAID
        $this->jsonRequest('POST', sprintf('/api/invoices/%d/payments', $this->aliceInvoiceId), [
            'amount_cents' => 4999,
            'currency' => 'EUR',
            'payment_method' => 'card',
            'idempotency_key' => 'alice-pay-dec-2026-002',
        ], $aliceToken);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $alreadyPaid = $this->decodeJsonResponse();
        self::assertIsArray($alreadyPaid['error']);
        self::assertSame('INVOICE_ALREADY_PAID', $alreadyPaid['error']['code']);
    }

    #[Test]
    public function gatewayDeclineRollsBackTransactionAndLeavesZeroPartialWrites(): void
    {
        $charlieToken = $this->login('charlie@rotterdamiron.test', 'MemberPass123!');

        $this->jsonRequest('POST', sprintf('/api/invoices/%d/payments', $this->charlieInvoiceId), [
            'amount_cents' => 3999,
            'currency' => 'EUR',
            'payment_method' => 'card_declined',
            'idempotency_key' => 'charlie-declined-001',
        ], $charlieToken);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_GATEWAY);
        $error = $this->decodeJsonResponse();
        self::assertIsArray($error['error']);
        self::assertSame('PAYMENT_GATEWAY_DECLINED', $error['error']['code']);

        $connection = $this->getDatabaseConnection();
        self::assertSame('OPEN', $connection->fetchOne('SELECT status FROM invoices WHERE id = ?', [$this->charlieInvoiceId]));
        self::assertNull($connection->fetchOne('SELECT paid_at FROM invoices WHERE id = ?', [$this->charlieInvoiceId]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM payments WHERE invoice_id = ?', [$this->charlieInvoiceId]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM outbox_events'));
    }

    private function resetAndSeedDatabase(): void
    {
        $container = static::getContainer();

        /** @var Connection $connection */
        $connection = $container->get(Connection::class);
        $connection->executeStatement('TRUNCATE TABLE outbox_events, payments, invoices, users, clubs RESTART IDENTITY CASCADE');

        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        $em->clear();

        /** @var UserPasswordHasherInterface $passwordHasher */
        $passwordHasher = $container->get(UserPasswordHasherInterface::class);

        $now = new DateTimeImmutable('2026-12-27T12:00:00Z', new DateTimeZone('UTC'));

        $amsterdam = new Club('Amsterdam Fit Club', $now);
        $rotterdam = new Club('Rotterdam Iron Gym', $now);
        $em->persist($amsterdam);
        $em->persist($rotterdam);

        $amsterdamAdmin = $this->createUser($passwordHasher, $amsterdam, 'admin@amsterdamfit.test', 'AdminPass123!', UserRole::ClubAdmin, $now);
        $alice = $this->createUser($passwordHasher, $amsterdam, 'alice@amsterdamfit.test', 'MemberPass123!', UserRole::Member, $now);
        $bob = $this->createUser($passwordHasher, $amsterdam, 'bob@amsterdamfit.test', 'MemberPass123!', UserRole::Member, $now);
        $rotterdamAdmin = $this->createUser($passwordHasher, $rotterdam, 'admin@rotterdamiron.test', 'AdminPass123!', UserRole::ClubAdmin, $now);
        $charlie = $this->createUser($passwordHasher, $rotterdam, 'charlie@rotterdamiron.test', 'MemberPass123!', UserRole::Member, $now);

        foreach ([$amsterdamAdmin, $alice, $bob, $rotterdamAdmin, $charlie] as $user) {
            $em->persist($user);
        }

        $aliceInvoice = new Invoice($amsterdam, $alice, 4999, 'EUR', 'Monthly Gym Membership', $now->modify('+7 days'), $now);
        $bobInvoice = new Invoice($amsterdam, $bob, 5999, 'EUR', 'Pro Membership + Sauna', $now->modify('+7 days'), $now);
        $charlieInvoice = new Invoice($rotterdam, $charlie, 3999, 'EUR', 'Basic Gym Membership', $now->modify('+7 days'), $now);

        foreach ([$aliceInvoice, $bobInvoice, $charlieInvoice] as $invoice) {
            $em->persist($invoice);
        }

        $em->flush();

        self::assertNotNull($aliceInvoice->id);
        self::assertNotNull($bobInvoice->id);
        self::assertNotNull($charlieInvoice->id);

        $this->aliceInvoiceId = $aliceInvoice->id;
        $this->bobInvoiceId = $bobInvoice->id;
        $this->charlieInvoiceId = $charlieInvoice->id;

        $em->clear();
    }

    private function createUser(
        UserPasswordHasherInterface $passwordHasher,
        Club $club,
        string $email,
        string $plainPassword,
        UserRole $role,
        DateTimeImmutable $createdAt,
    ): User {
        $user = new User($club, $email, '!pending!', $role, $createdAt);
        $user->updatePasswordHash($passwordHasher->hashPassword($user, $plainPassword));

        return $user;
    }

    private function login(string $email, string $password): string
    {
        $this->jsonRequest('POST', '/api/auth/login', [
            'email' => $email,
            'password' => $password,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $data = $this->decodeJsonResponse();
        self::assertIsString($data['access_token']);

        return $data['access_token'];
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function jsonRequest(string $method, string $uri, ?array $payload = null, ?string $token = null): void
    {
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];
        if ($token !== null) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        $content = $payload !== null ? json_encode($payload, JSON_THROW_ON_ERROR) : null;

        $this->client->request(
            method: $method,
            uri: $uri,
            server: $headers,
            content: $content,
        );
    }

    /** @return array<string, mixed> */
    private function decodeJsonResponse(): array
    {
        $rawContent = $this->client->getResponse()->getContent();
        self::assertIsString($rawContent);

        $decoded = json_decode($rawContent, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function getDatabaseConnection(): Connection
    {
        /** @var Connection $connection */
        $connection = static::getContainer()->get(Connection::class);

        return $connection;
    }
}
