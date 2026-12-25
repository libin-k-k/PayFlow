<?php

namespace App\Modules\Payments\Application\Commands;

use App\Modules\Payments\Domain\Enums\PaymentStatus;

final readonly class TransitionPaymentCommand
{
    public function __construct(
        public string $merchantId,
        public string $paymentId,
        public PaymentStatus $toStatus,
        public ?string $providerReference = null,
        public ?string $reason = null,
    ) {}
}
