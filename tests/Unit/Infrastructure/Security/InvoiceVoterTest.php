<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Security;

use App\Domain\Enum\UserRole;
use App\Domain\Entity\Club;
use App\Domain\Entity\Invoice;
use App\Domain\Entity\User;
use App\Infrastructure\Security\InvoiceVoter;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class InvoiceVoterTest extends TestCase
{
    private InvoiceVoter $voter;

    protected function setUp(): void
    {
        $this->voter = new InvoiceVoter();
    }

    #[Test]
    public function supportsOnlyInvoiceAttributesAndInvoiceType(): void
    {
        self::assertTrue($this->voter->supportsAttribute(InvoiceVoter::VIEW));
        self::assertTrue($this->voter->supportsAttribute(InvoiceVoter::PAY));
        self::assertFalse($this->voter->supportsAttribute('INVOICE_DELETE'));

        self::assertTrue($this->voter->supportsType(Invoice::class));
        self::assertFalse($this->voter->supportsType(User::class));
    }

    #[Test]
    public function abstainsOnUnsupportedAttributeOrSubject(): void
    {
        $club = $this->createClub(1, 'Amsterdam Fit Club');
        $alice = $this->createUser(10, $club, 'alice@amsterdamfit.test', UserRole::Member);
        $invoice = $this->createInvoice(100, $club, $alice);
        $token = $this->createToken($alice);

        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            $this->voter->vote($token, $invoice, ['UNSUPPORTED_ATTRIBUTE']),
        );
        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            $this->voter->vote($token, $alice, [InvoiceVoter::PAY]),
        );
    }

    #[Test]
    #[DataProvider('invoiceAttributeProvider')]
    public function allowsMemberToAccessOwnInvoice(string $attribute): void
    {
        $club = $this->createClub(1, 'Amsterdam Fit Club');
        $alice = $this->createUser(10, $club, 'alice@amsterdamfit.test', UserRole::Member);
        $invoice = $this->createInvoice(100, $club, $alice);

        $vote = new Vote();
        $result = $this->voter->vote($this->createToken($alice), $invoice, [$attribute], $vote);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $result);
        self::assertSame([], $vote->reasons);
    }

    #[Test]
    #[DataProvider('invoiceAttributeProvider')]
    public function deniesMemberAccessingAnotherMembersInvoiceInSameClub(string $attribute): void
    {
        $club = $this->createClub(1, 'Amsterdam Fit Club');
        $alice = $this->createUser(10, $club, 'alice@amsterdamfit.test', UserRole::Member);
        $bob = $this->createUser(11, $club, 'bob@amsterdamfit.test', UserRole::Member);
        $bobsInvoice = $this->createInvoice(101, $club, $bob);

        $vote = new Vote();
        $result = $this->voter->vote($this->createToken($alice), $bobsInvoice, [$attribute], $vote);

        self::assertSame(VoterInterface::ACCESS_DENIED, $result);
        self::assertSame(['Members can only view or pay their own invoices.'], $vote->reasons);
    }

    #[Test]
    #[DataProvider('invoiceAttributeProvider')]
    public function allowsClubAdminToAccessAnyInvoiceInSameClub(string $attribute): void
    {
        $club = $this->createClub(1, 'Amsterdam Fit Club');
        $admin = $this->createUser(1, $club, 'admin@amsterdamfit.test', UserRole::ClubAdmin);
        $alice = $this->createUser(10, $club, 'alice@amsterdamfit.test', UserRole::Member);
        $invoice = $this->createInvoice(100, $club, $alice);

        $result = $this->voter->vote($this->createToken($admin), $invoice, [$attribute]);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $result);
    }

    #[Test]
    #[DataProvider('invoiceAttributeProvider')]
    public function deniesClubAdminAccessingAnotherClubsInvoice(string $attribute): void
    {
        $amsterdam = $this->createClub(1, 'Amsterdam Fit Club');
        $rotterdam = $this->createClub(2, 'Rotterdam Iron Gym');
        $amsterdamAdmin = $this->createUser(1, $amsterdam, 'admin@amsterdamfit.test', UserRole::ClubAdmin);
        $charlie = $this->createUser(20, $rotterdam, 'charlie@rotterdamiron.test', UserRole::Member);
        $charliesInvoice = $this->createInvoice(200, $rotterdam, $charlie);

        $vote = new Vote();
        $result = $this->voter->vote($this->createToken($amsterdamAdmin), $charliesInvoice, [$attribute], $vote);

        self::assertSame(VoterInterface::ACCESS_DENIED, $result);
        self::assertSame(['Cross-club invoice access is forbidden.'], $vote->reasons);
    }

    #[Test]
    #[DataProvider('invoiceAttributeProvider')]
    public function deniesUnauthenticatedUser(string $attribute): void
    {
        $club = $this->createClub(1, 'Amsterdam Fit Club');
        $alice = $this->createUser(10, $club, 'alice@amsterdamfit.test', UserRole::Member);
        $invoice = $this->createInvoice(100, $club, $alice);

        $vote = new Vote();
        $result = $this->voter->vote($this->createToken(null), $invoice, [$attribute], $vote);

        self::assertSame(VoterInterface::ACCESS_DENIED, $result);
        self::assertSame(['User is not authenticated.'], $vote->reasons);
    }

    /** @return iterable<string, array{string}> */
    public static function invoiceAttributeProvider(): iterable
    {
        yield 'view' => [InvoiceVoter::VIEW];
        yield 'pay' => [InvoiceVoter::PAY];
    }

    private function createToken(?User $user): TokenInterface
    {
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($user);

        return $token;
    }

    private function createClub(int $id, string $name): Club
    {
        $club = new Club($name, new DateTimeImmutable('2026-12-01T00:00:00Z'));
        $this->setEntityId($club, $id);

        return $club;
    }

    private function createUser(int $id, Club $club, string $email, UserRole $role): User
    {
        $user = new User($club, $email, 'hashed-password', $role, new DateTimeImmutable('2026-12-01T00:00:00Z'));
        $this->setEntityId($user, $id);

        return $user;
    }

    private function createInvoice(int $id, Club $club, User $member): Invoice
    {
        $invoice = new Invoice(
            club: $club,
            member: $member,
            amountCents: 4999,
            currency: 'EUR',
            description: 'Monthly Membership',
            dueAt: new DateTimeImmutable('2026-12-31T00:00:00Z'),
            createdAt: new DateTimeImmutable('2026-12-01T00:00:00Z'),
        );
        $this->setEntityId($invoice, $id);

        return $invoice;
    }

    private function setEntityId(object $entity, int $id): void
    {
        $property = new ReflectionProperty($entity, 'id');
        $property->setValue($entity, $id);
    }
}
