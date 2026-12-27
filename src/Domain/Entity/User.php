<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use App\Domain\Enum\UserRole;
use App\Infrastructure\Persistence\UserRepository;
use DateTimeImmutable;
use Deprecated;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\Index(name: 'idx_users_club_id', columns: ['club_id'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(name: 'club_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    public readonly Club $club;

    /** @var non-empty-string */
    #[ORM\Column(length: 180, unique: true)]
    public readonly string $email;

    #[ORM\Column(length: 255)]
    private string $passwordHash;

    #[ORM\Column(length: 30, enumType: UserRole::class)]
    public readonly UserRole $role;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public readonly DateTimeImmutable $createdAt;

    public function __construct(
        Club               $club,
        string             $email,
        string             $passwordHash,
        UserRole           $role,
        ?DateTimeImmutable $createdAt = null,
    ) {
        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail === '') {
            throw new InvalidArgumentException('User email cannot be empty.');
        }
        if ($passwordHash === '') {
            throw new InvalidArgumentException('Password hash cannot be empty.');
        }

        $this->club = $club;
        $this->email = $normalizedEmail;
        $this->passwordHash = $passwordHash;
        $this->role = $role;
        $this->createdAt = $createdAt ?? new DateTimeImmutable();
    }

    /** @return non-empty-string */
    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return array_values(array_unique([$this->role->value, 'ROLE_USER']));
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function updatePasswordHash(string $passwordHash): void
    {
        if ($passwordHash === '') {
            throw new InvalidArgumentException('Password hash cannot be empty.');
        }

        $this->passwordHash = $passwordHash;
    }

    #[Deprecated(message: 'No plaintext credentials are stored on User.', since: 'Symfony 7.3')]
    public function eraseCredentials(): void
    {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'clubId' => $this->club->id,
            'email' => '[REDACTED]',
            'passwordHash' => '[REDACTED]',
            'role' => $this->role->value,
            'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
