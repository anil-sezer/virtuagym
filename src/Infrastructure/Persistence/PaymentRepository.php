<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Entity\Club;
use App\Domain\Entity\Payment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Payment>
 */
class PaymentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Payment::class);
    }

    /**
     * Looks up a payment using the tenant-scoped unique index (club_id, idempotency_key).
     */
    public function findByClubAndIdempotencyKey(Club $club, string $idempotencyKey): ?Payment
    {
        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '') {
            return null;
        }

        return $this->findOneBy([
            'club' => $club,
            'idempotencyKey' => $trimmedKey,
        ]);
    }
}
