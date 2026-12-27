<?php

declare(strict_types=1);

namespace App\Domain\Enum;

enum InvoiceStatus: string
{
    case Open = 'OPEN';
    case Paid = 'PAID';
}
