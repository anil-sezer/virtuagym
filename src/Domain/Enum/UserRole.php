<?php

declare(strict_types=1);

namespace App\Domain\Enum;

/**
 * Application roles aligned with Symfony Security's ROLE_ prefix convention.
 */
enum UserRole: string
{
    case Member = 'ROLE_MEMBER';
    case ClubAdmin = 'ROLE_CLUB_ADMIN';
}
