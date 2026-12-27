<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Entity\Invoice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Invoice>
 */
class InvoiceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Invoice::class);
    }

    public function findById(int $id): ?Invoice
    {
        return $this->find($id);
    }

    /**
     * Loads the invoice with a PostgreSQL row-level write lock (SELECT ... FOR UPDATE).
     *
     * Must be called inside an active database transaction (Doctrine throws
     * TransactionRequiredException otherwise). Locks only the invoice row rather
     * than joining clubs/users to avoid unnecessary cross-member lock contention.
     */
    public function findForUpdate(int $id): ?Invoice
    {
        return $this->find($id, LockMode::PESSIMISTIC_WRITE);
    }
}
