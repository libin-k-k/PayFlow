<?php

namespace App\Modules\Payments\Domain\Enums;

enum PaymentStatus: string
{
    case CREATED = 'CREATED';
    case PROCESSING = 'PROCESSING';
    case AUTHORIZED = 'AUTHORIZED';
    case CAPTURED = 'CAPTURED';
    case FAILED = 'FAILED';
    case CANCELLED = 'CANCELLED';
    case UNKNOWN = 'UNKNOWN';
    case PENDING = 'PENDING';
    case EXPIRED = 'EXPIRED';
}
