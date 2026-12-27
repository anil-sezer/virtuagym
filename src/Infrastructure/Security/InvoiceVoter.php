<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\Enum\UserRole;
use App\Domain\Entity\Invoice;
use App\Domain\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Enforces tenant (club_id), ownership (member_id), and role authorization on Invoice operations.
 *
 * @extends Voter<string, Invoice>
 */
final class InvoiceVoter extends Voter
{
    public const string VIEW = 'INVOICE_VIEW';
    public const string PAY = 'INVOICE_PAY';

    public function supportsAttribute(string $attribute): bool
    {
        return $attribute === self::VIEW || $attribute === self::PAY;
    }

    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Invoice::class, true);
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof Invoice;
    }

    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null,
    ): bool {
        $user = $token->getUser();
        if (!$user instanceof User) {
            $vote?->addReason('User is not authenticated.');

            return false;
        }

        // Tenant boundary always applies first: even a club admin cannot cross clubs.
        if ($user->club->id === null || $subject->club->id === null || $user->club->id !== $subject->club->id) {
            $vote?->addReason('Cross-club invoice access is forbidden.');

            return false;
        }

        return match ($user->role) {
            UserRole::ClubAdmin => true,
            UserRole::Member => $this->isInvoiceOwner($user, $subject, $vote),
        };
    }

    private function isInvoiceOwner(User $user, Invoice $invoice, ?Vote $vote): bool
    {
        $isOwner = $user->id !== null
            && $invoice->member->id !== null
            && $user->id === $invoice->member->id;

        if (!$isOwner) {
            $vote?->addReason('Members can only view or pay their own invoices.');
        }

        return $isOwner;
    }
}
