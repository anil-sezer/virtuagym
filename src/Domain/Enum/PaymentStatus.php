<?php

declare(strict_types=1);

namespace App\Domain\Enum;

enum PaymentStatus: string
{
    case Succeeded = 'SUCCEEDED';
    case Failed = 'FAILED';
}
