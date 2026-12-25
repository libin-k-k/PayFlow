<?php

namespace App\Modules\Payments\Domain\Exceptions;

use App\Modules\Payments\Domain\Enums\PaymentStatus;
use DomainException;

final class InvalidPaymentTransitionException extends DomainException
{
    public function __construct(PaymentStatus $from, PaymentStatus $to)
    {
        parent::__construct(sprintf(
            'Invalid payment state transition from %s to %s.',
            $from->value,
            $to->value,
        ));
    }
}
