<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Infrastructure\Persistence\ClubRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use LogicException;

#[ORM\Entity(repositoryClass: ClubRepository::class)]
#[ORM\Table(name: 'clubs')]
class Club
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 120)]
    public readonly string $name;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public readonly DateTimeImmutable $createdAt;

    public function __construct(string $name, ?DateTimeImmutable $createdAt = null)
    {
        $trimmedName = trim($name);
        if ($trimmedName === '') {
            throw new InvalidArgumentException('Club name cannot be empty.');
        }

        $this->name = $trimmedName;
        $this->createdAt = $createdAt ?? new DateTimeImmutable();
    }

    /**
     * Narrows the Doctrine-generated ID to a non-null int for code paths that require a flushed Club.
     */
    public function persistedId(): int
    {
        return $this->id ?? throw new LogicException('Club has not been persisted yet.');
    }
}
