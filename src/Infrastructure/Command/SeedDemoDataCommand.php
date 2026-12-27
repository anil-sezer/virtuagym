<?php

declare(strict_types=1);

namespace App\Infrastructure\Command;

use App\Domain\Enum\PaymentStatus;
use App\Domain\Enum\UserRole;
use App\Domain\Entity\Club;
use App\Domain\Entity\Invoice;
use App\Domain\Entity\Payment;
use App\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:seed',
    description: 'Seed idempotent demo clubs, users, and invoices for local development and interview walkthroughs.',
)]
final readonly class SeedDemoDataCommand
{
    private const string PRIMARY_CLUB_NAME = 'Amsterdam Fit Club';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $existingClub = $this->entityManager
            ->getRepository(Club::class)
            ->findOneBy(['name' => self::PRIMARY_CLUB_NAME]);

        if ($existingClub !== null) {
            $io->note('Demo data already exists; skipping seed (idempotent).');

            return Command::SUCCESS;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        /** @var list<array{id: int|null, club: string, member: string, amount: string, status: string}> $seededInvoices */
        $seededInvoices = $this->entityManager->wrapInTransaction(function () use ($now): array {
            $amsterdamClub = new Club(self::PRIMARY_CLUB_NAME, $now);
            $rotterdamClub = new Club('Rotterdam Iron Gym', $now);

            $this->entityManager->persist($amsterdamClub);
            $this->entityManager->persist($rotterdamClub);

            $amsterdamAdmin = $this->createUser($amsterdamClub, 'admin@amsterdamfit.test', 'AdminPass123!', UserRole::ClubAdmin, $now);
            $alice = $this->createUser($amsterdamClub, 'alice@amsterdamfit.test', 'MemberPass123!', UserRole::Member, $now);
            $bob = $this->createUser($amsterdamClub, 'bob@amsterdamfit.test', 'MemberPass123!', UserRole::Member, $now);

            $rotterdamAdmin = $this->createUser($rotterdamClub, 'admin@rotterdamiron.test', 'AdminPass123!', UserRole::ClubAdmin, $now);
            $charlie = $this->createUser($rotterdamClub, 'charlie@rotterdamiron.test', 'MemberPass123!', UserRole::Member, $now);

            foreach ([$amsterdamAdmin, $alice, $bob, $rotterdamAdmin, $charlie] as $user) {
                $this->entityManager->persist($user);
            }

            $aliceOpenInvoice = new Invoice(
                club: $amsterdamClub,
                member: $alice,
                amountCents: 4999,
                currency: 'EUR',
                description: 'Monthly Gym Membership - December 2026',
                dueAt: $now->modify('+7 days'),
                createdAt: $now,
            );

            $alicePaidAt = $now->modify('-25 days');
            $alicePaidInvoice = new Invoice(
                club: $amsterdamClub,
                member: $alice,
                amountCents: 4999,
                currency: 'EUR',
                description: 'Monthly Gym Membership - November 2026',
                dueAt: $now->modify('-23 days'),
                createdAt: $now->modify('-30 days'),
            );
            $alicePaidInvoice->markPaid($alicePaidAt);

            $alicePriorPayment = new Payment(
                club: $amsterdamClub,
                invoice: $alicePaidInvoice,
                paidBy: $alice,
                idempotencyKey: 'seed-alice-nov-2026',
                amountCents: 4999,
                currency: 'EUR',
                paymentMethod: 'card',
                status: PaymentStatus::Succeeded,
                gatewayReference: 'gw_seed_alice_nov_2026',
                createdAt: $alicePaidAt,
            );

            $bobOpenInvoice = new Invoice(
                club: $amsterdamClub,
                member: $bob,
                amountCents: 5999,
                currency: 'EUR',
                description: 'Pro Membership + Sauna - December 2026',
                dueAt: $now->modify('+7 days'),
                createdAt: $now,
            );

            $charlieOpenInvoice = new Invoice(
                club: $rotterdamClub,
                member: $charlie,
                amountCents: 3999,
                currency: 'EUR',
                description: 'Basic Gym Membership - December 2026',
                dueAt: $now->modify('+7 days'),
                createdAt: $now,
            );

            foreach ([$aliceOpenInvoice, $alicePaidInvoice, $alicePriorPayment, $bobOpenInvoice, $charlieOpenInvoice] as $entity) {
                $this->entityManager->persist($entity);
            }

            $this->entityManager->flush();

            return array_map(
                static fn (Invoice $invoice): array => [
                    'id' => $invoice->id,
                    'club' => $invoice->club->name,
                    'member' => $invoice->member->email,
                    'amount' => sprintf('%.2f %s', $invoice->amountCents / 100, $invoice->currency),
                    'status' => $invoice->status->value,
                ],
                [$aliceOpenInvoice, $alicePaidInvoice, $bobOpenInvoice, $charlieOpenInvoice],
            );
        });

        $io->success('Seeded demo clubs, users, and invoices.');
        $io->table(
            ['Email', 'Password (demo only)', 'Role', 'Club'],
            [
                ['admin@amsterdamfit.test', 'AdminPass123!', UserRole::ClubAdmin->value, 'Amsterdam Fit Club'],
                ['alice@amsterdamfit.test', 'MemberPass123!', UserRole::Member->value, 'Amsterdam Fit Club'],
                ['bob@amsterdamfit.test', 'MemberPass123!', UserRole::Member->value, 'Amsterdam Fit Club'],
                ['admin@rotterdamiron.test', 'AdminPass123!', UserRole::ClubAdmin->value, 'Rotterdam Iron Gym'],
                ['charlie@rotterdamiron.test', 'MemberPass123!', UserRole::Member->value, 'Rotterdam Iron Gym'],
            ],
        );
        $io->table(
            ['Invoice ID', 'Club', 'Member', 'Amount', 'Status'],
            array_map(
                static fn (array $row): array => [
                    (string) $row['id'],
                    $row['club'],
                    $row['member'],
                    $row['amount'],
                    $row['status'],
                ],
                $seededInvoices,
            ),
        );

        return Command::SUCCESS;
    }

    private function createUser(
        Club $club,
        string $email,
        #[\SensitiveParameter] string $plainPassword,
        UserRole $role,
        \DateTimeImmutable $createdAt,
    ): User {
        $user = new User($club, $email, '!pending!', $role, $createdAt);
        $user->updatePasswordHash($this->passwordHasher->hashPassword($user, $plainPassword));

        return $user;
    }
}
